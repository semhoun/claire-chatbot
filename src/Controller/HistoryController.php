<?php

declare(strict_types=1);

namespace App\Controller;

use App\Brain\ChatHistory\UserChatHistory;
use App\Entity\ChatHistory as ChatHistoryEntity;
use App\Job\Web\StartThreadJob;
use App\Renderer\ChatDataRenderer;
use App\Services\Auth;
use App\Services\ChatGenerationBusyException;
use App\Services\ChatStreamPublisher;
use App\Services\ChatStreamSubscriber;
use App\Services\ChatThreadLock;
use App\Services\Queue\QueueDispatcherInterface;
use App\Services\SemanticMemoryRegistry;
use App\Services\Session\Trait\SessionFromRequest;
use App\Services\Settings;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final readonly class HistoryController
{
    use SessionFromRequest;

    public function __construct(
        private ChatDataRenderer $chatDataRenderer,
        private EntityManagerInterface $entityManager,
        private Settings $settings,
        private ChatStreamPublisher $chatStreamPublisher,
        private QueueDispatcherInterface $queueDispatcher,
        private Filesystem $filesystem,
    ) {
    }

    /**
     * Crée une nouvelle conversation :
     * - génère un nouveau threadId
     * - le place dans la session sous `threadId`
     * - retourne un fragment HTML vide pour remplacer la zone #messages
     */
    public function create(Request $request, Response $response): Response
    {
        $session = $this->getSession($request);
        // A new stream channel prevents the previous SSE connection from
        // consuming events intended for the conversation being created.
        $sessionId = uniqid('sess-', true);

        $session->get('brain_avatar');
        // Nouveau thread
        $threadId = uniqid(UserChatHistory::CHAT_WEB, true);
        $userId = (string) $session->get(Auth::USERID);
        if ($userId === '') {
            return $response->withStatus(403);
        }

        try {
            $this->queueDispatcher->dispatch(
                StartThreadJob::class,
                [
                    'threadId' => $threadId,
                    'sessionId' => $sessionId,
                    'session' => $session->all(),
                ],
                $this->settings->get('queue.defaultQueue')
            );
        } catch (\App\Services\AddonUnavailable) {
            $response->getBody()->write(json_encode(\App\Services\AddonUnavailable::ERROR, JSON_THROW_ON_ERROR));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(422);
        } catch (ChatGenerationBusyException) {
            return $response->withStatus(409);
        }

        $response->getBody()->write(json_encode([
            'threadId' => $threadId,
            'sessionId' => $sessionId,
        ], JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Compte le nombre d'historiques de conversation associés à l'utilisateur en session.
     * - Récupère l'ID utilisateur depuis la session
     * - Interroge le référentiel d'historique pour obtenir le compte
     * - Écrit le résultat en tant que réponse.
     *
     * @param Request $request L'objet requête contenant les informations de la requête HTTP.
     * @param Response $response L'objet réponse pour envoyer les données de la réponse HTTP.
     *
     * @return Response La réponse contenant le nombre d'historiques de conversation de l'utilisateur.
     */
    public function count(Request $request, Response $response): Response
    {
        $session = $this->getSession($request);

        $userId = (string) $session->get(Auth::USERID);
        $count = $this->entityManager->getRepository(ChatHistoryEntity::class)->countByUserId($userId);
        $response->getBody()->write((string) $count);
        return $response;
    }

    /**
     * Récupère la liste des historiques de conversation de l'utilisateur en session.
     * - Charge les historiques appartenant à l'utilisateur identifié via la session
     * - Retourne les métadonnées JSON, sans les messages ni les données utilisateur.
     *
     * @param Request $request La requête HTTP courante
     * @param Response $response La réponse HTTP courante
     *
     * @return Response La réponse modifiée contenant le rendu des historiques
     */
    public function list(Request $request, Response $response): Response
    {
        $session = $this->getSession($request);

        $userId = (string) $session->get(Auth::USERID);
        $histories = $this->entityManager->getRepository(ChatHistoryEntity::class)->getHistoryList($userId);
        $response->getBody()->write(json_encode([
            'histories' => array_values(array_map(static fn (ChatHistoryEntity $chatHistoryEntity): array => [
                'threadId' => $chatHistoryEntity->getThreadId(),
                'title' => ! $chatHistoryEntity->getTitle() ? 'Conversation' : $chatHistoryEntity->getTitle(),
                'summary' => trim($chatHistoryEntity->getSummary() ?? ''),
                'updatedAt' => $chatHistoryEntity->getUpdatedAt()->format(DATE_ATOM),
            ], $histories)),
        ], JSON_THROW_ON_ERROR));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Ouvre une conversation de l'historique et remplace la conversation courante.
     * - Vérifie que l'historique appartient à l'utilisateur en session
     * - Met à jour la session `threadId` avec le `thread_id` sélectionné
     * - Retourne le HTML des messages pour remplacer le conteneur #messages (HTMX).
     */
    public function open(Request $request, Response $response): Response
    {
        $session = $this->getSession($request);

        $userId = (string) $session->get(Auth::USERID);
        if ($userId === '') {
            return $response->withStatus(403);
        }

        $threadId = $request->getAttribute('threadId');
        if ($threadId === null) {
            return $response->withStatus(400);
        }

        $session->set('threadId', $threadId);

        $userChatHistory = new UserChatHistory(
            session: $session,
            pdo: $this->entityManager->getConnection()->getNativeConnection(),
            contextWindow: $this->settings->get('llm.openai.contextWindow'),
            threadId: $threadId,
            createIfMissing: false,
        );

        $messages = $userChatHistory->getFormattedMessages();
        if ($messages === []) {
            return $response->withStatus(400);
        }

        // sessionId from request (per-tab SSE binding key)
        $sessionId = trim((string) ($request->getParsedBody()['sessionId'] ?? $request->getQueryParams()['sessionId'] ?? ''));
        $this->publishSnapshot($threadId, $userChatHistory, $sessionId, $userId);

        $response->getBody()->write(json_encode([
            'threadId' => $threadId,
        ], JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Supprime une conversation (par threadId) appartenant à l'utilisateur courant.
     * Retourne 204 en cas de succès (prévu pour HTMX: suppression de l'élément de liste côté client).
     */
    public function delete(Request $request, Response $response): Response
    {
        $session = $this->getSession($request);

        $userId = (string) $session->get(Auth::USERID);
        if ($userId === '') {
            return $response->withStatus(403);
        }

        $threadId = $request->getAttribute('threadId');
        if (! is_string($threadId) || $threadId === '') {
            return $response->withStatus(400);
        }

        try {
            // Keep the RAII lock alive until this method exits, including early returns.
            $chatThreadLock = new ChatThreadLock($this->entityManager->getConnection()->getNativeConnection(), $userId, $threadId);
        } catch (\RuntimeException) {
            return $response->withStatus(409);
        }

        $chatGenerationState = $this->chatStreamPublisher->generationState();
        $chatGenerationState->set($userId, $threadId, '', 'deleted', false);
        if (! $this->entityManager->getRepository(ChatHistoryEntity::class)->deleteThread($userId, $threadId, $this->filesystem)) {
            return $response->withStatus(400);
        }

        $chatGenerationState->confirmDeletion($userId, $threadId);

        // Important for HTMX swap: return 200 with an empty body so that
        // hx-swap="outerHTML" on the <li> effectively removes the element.
        $response->getBody()->write('');
        return $response->withStatus(200);
    }

    /**
     * Supprime le dernier échange de la conversation courante et retourne le message utilisateur supprimé.
     */
    public function deleteLastExchange(Request $request, Response $response): Response
    {
        $session = $this->getSession($request);

        $userId = (string) $session->get(Auth::USERID);
        if ($userId === '') {
            return $response->withStatus(403);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $query = $request->getQueryParams();
        $threadId = trim((string) ($body['threadId']
            ?? $query['threadId']
            ?? $session->get('threadId')
            ?? ''));
        if ($threadId === '') {
            return $response->withStatus(400);
        }

        try {
            // Keep the RAII lock alive until this method exits, including early returns.
            $chatThreadLock = new ChatThreadLock($this->entityManager->getConnection()->getNativeConnection(), $userId, $threadId);
        } catch (\RuntimeException) {
            return $response->withStatus(409);
        }

        if ($this->entityManager->getConnection()->fetchOne(
            "SELECT id FROM chat_turn WHERE user_id = ? AND thread_id = ? AND status = 'running'",
            [$userId, $threadId],
        ) !== false || $this->chatStreamPublisher->generationState()->snapshot($userId, $threadId)['responding']) {
            return $response->withStatus(409);
        }

        $history = $this->entityManager
            ->getRepository(ChatHistoryEntity::class)
            ->getCurrentUserChatHistory($session, $threadId);
        if (! $history instanceof ChatHistoryEntity) {
            return $response->withStatus(404);
        }

        $session->set('threadId', $threadId);

        $connection = $this->entityManager->getConnection();
        $semanticMemory = $this->semanticMemoryAvailable();
        [$userChatHistory, $removedMessage] = $connection->transactional(function () use (
            $connection,
            $semanticMemory,
            $session,
            $userId,
            $threadId,
        ): array {
            $userChatHistory = new UserChatHistory(
                session: $session,
                pdo: $connection->getNativeConnection(),
                contextWindow: $this->settings->get('llm.openai.contextWindow'),
                threadId: $threadId,
                createIfMissing: false,
            );
            $sourceIds = [];
            $hasUserMessage = false;
            foreach (array_reverse($userChatHistory->getDisplayMessages()) as $message) {
                foreach ([$message->getId(), $message->getMetadata('claire_submission_id'),
                    $message->getMetadata('claire_message_id'),
                ] as $id) {
                    if (is_string($id) && $id !== '') {
                        $sourceIds[] = $id;
                    }
                }

                if ($message instanceof UserMessage && ! $message instanceof ToolResultMessage) {
                    $hasUserMessage = true;
                    break;
                }
            }

            if ($semanticMemory && $hasUserMessage) {
                new SemanticMemoryRegistry($connection)->invalidateSources($userId, $threadId, array_unique($sourceIds));
            }

            return [$userChatHistory, $userChatHistory->removeLastExchange()];
        });
        if ($removedMessage === null) {
            return $response->withStatus(400);
        }

        // sessionId from request (per-tab SSE binding key)
        $sessionId = trim((string) ($body['sessionId'] ?? $query['sessionId'] ?? ''));
        $messages = $this->publishSnapshot(
            $threadId,
            $userChatHistory,
            $sessionId,
            $userId,
            $removedMessage
        );

        $response->getBody()->write(json_encode([
            'threadId' => $threadId,
            'removedMessage' => $removedMessage,
            'messages' => $messages,
        ], JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }

    private function semanticMemoryAvailable(): bool
    {
        $connection = $this->entityManager->getConnection();
        $missing = 0;
        foreach (SemanticMemoryRegistry::TABLES as $table) {
            try {
                // A savepoint also protects an outer PostgreSQL transaction on legacy schemas.
                $connection->transactional(static function () use ($connection, $table): void {
                    $connection->executeQuery('SELECT 1 FROM ' . $table . ' WHERE 1 = 0')->free();
                });
            } catch (TableNotFoundException) {
                ++$missing;
            }
        }

        if ($missing === 0) {
            return true;
        }

        if ($missing !== count(SemanticMemoryRegistry::TABLES)
            || $this->settings->get('llm.semanticMemory.enabled', false)) {
            throw new \RuntimeException('Semantic memory schema is incomplete; refusing source deletion.');
        }

        return false;
    }

    /** @return array<int, array<string, mixed>> */
    private function publishSnapshot(
        string $threadId,
        ?UserChatHistory $userChatHistory,
        string $sessionId,
        string $userId,
        ?string $restoredMessage = null
    ): array {
        $snapshot = $this->chatStreamPublisher->generationState()->capture(
            $userId,
            $threadId,
            function () use ($userChatHistory, $userId): array {
                $userChatHistory?->refresh();
                $messages = $userChatHistory?->getFormattedMessages() ?? [];
                return [
                    'messages' => $this->chatDataRenderer->messages($messages, $userId),
                    'audioRequestIds' => array_column(array_filter(
                        $messages,
                        static fn (array $message): bool => isset($message['audioRequestId'])
                    ), 'audioRequestId', 'id'),
                ];
            },
        );
        $messages = $snapshot['messages'];

        // HTTP-only callers have no tab channel to notify.
        if ($sessionId === '') {
            return $messages;
        }

        $this->chatStreamPublisher->publish(ChatStreamSubscriber::scope($userId, $sessionId), 'chat.snapshot', [
            'threadId' => $threadId,
            'sessionId' => $sessionId,
            'messages' => $messages,
            'restoredMessage' => $restoredMessage,
            ...$snapshot,
        ]);

        return $messages;
    }
}
