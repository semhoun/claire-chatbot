<?php

declare(strict_types=1);

namespace App\Brain;

use App\Brain\ChatHistory\SummaryChatHistory;
use App\Brain\ChatHistory\UserChatHistory;
use App\Services\Auth;
use App\Services\Session\SessionInterface;
use App\Services\Settings;
use Doctrine\DBAL\Connection;
use NeuronAI\Chat\History\MessageStoreInterface;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Providers\AIProviderInterface;

/**
 * Agent responsible for generating concise titles and summaries for chat conversations
 * using an AI provider and persisting them to the database.
 */
class Summary extends \NeuronAI\Agent\Agent
{
    public function __construct(
        protected readonly Connection $connection,
        protected readonly Settings $settings,
        protected readonly SessionInterface $session,
        protected readonly ?string $threadId = null,
    ) {
        parent::__construct(workflowId: $threadId);

        new \App\Brain\Event\TimestampObserver()->subscribeTo($this);
        new \App\Brain\Observability\Observer()->subscribeTo($this);
    }

    public function generateAndPersist(bool $evolveLongTermMemory = false): void
    {
        $owner = ['user_id' => $this->session->get(Auth::USERID), 'thread_id' => $this->threadId];
        $before = $this->connection->fetchAssociative(
            'SELECT revision, current_turn_id FROM chat_history WHERE user_id = ? AND thread_id = ?',
            array_values($owner),
        );
        if ($before === false || $before['current_turn_id'] !== null) {
            throw new \RuntimeException('Summary requires a completed conversation');
        }

        $longTermMemory = new LongTermMemory(
            connection: $this->connection,
            session: $this->session,
            maxCharacters: $this->settings->get('llm.longTermMemory.maxCharacters'),
        );
        $memorySnapshot = $longTermMemory->snapshot();
        $currentMemory = mb_substr(
            $memorySnapshot, 0, max(0, $this->settings->get('llm.longTermMemory.maxCharacters'))
        );
        $userMessage = new UserMessage(
            "Génère 'title', 'summary' et 'memory'.\n\nMémoire actuelle à faire évoluer :\n"
            . ($currentMemory === '' ? '(vide)' : $currentMemory)
        );
        $message = $this->chat($userMessage)->getMessage();
        $jsonContent = $this->extractJsonContent($message->getContent());

        $this->connection->transactional(function () use (
            $jsonContent, $before, $owner, $evolveLongTermMemory, $longTermMemory, $memorySnapshot
        ): void {
            $affected = $this->connection->update(UserChatHistory::TABLE, [
                'title' => $jsonContent['title'],
                'summary' => $jsonContent['summary'],
                'revision' => (int) $before['revision'] + 1,
            ], $owner + ['revision' => $before['revision'], 'current_turn_id' => null]);
            if ($affected !== 1) {
                throw new \RuntimeException('Chat history changed; refusing stale summary');
            }

            if ($evolveLongTermMemory) {
                $longTermMemory->store($jsonContent['memory'], $memorySnapshot);
            }
        });
    }

    #[\Override]
    protected function messageStore(): MessageStoreInterface
    {
        $userChatHistory = new UserChatHistory(
            session: $this->session,
            pdo: $this->connection->getNativeConnection(),
            contextWindow: $this->settings->get('llm.openai.contextWindow'),
            threadId: $this->threadId,
            createIfMissing: false,
        );
        $summaryChatHistory = new SummaryChatHistory();
        foreach ($userChatHistory->getMessages() as $message) {
            $summaryChatHistory->append($this->requireWorkflowId(), $message);
        }

        return $summaryChatHistory;
    }

    #[\Override]
    protected function contextWindow(): int
    {
        return $this->settings->get('llm.openai.contextWindow');
    }

    #[\Override]
    protected function instructions(): string
    {
        return <<<EOF
Tu génères le titre et le résumé d'une conversation, puis tu fais évoluer la mémoire durable de l'utilisateur.
Règles:
  1) Réponds exclusivement avec un JSON avec les clés "title", "summary" et "memory".
  2) Le titre "title" en français, clair, <= 80 caractères, sans guillemets décoratifs.
  3) Le résumé "summary" en français, 1 à 3 phrases, <= 400 caractères, pas de balises Markdown.
  4) "memory" est une synthèse évolutive de la mémoire actuelle et des informations durables de la conversation.
  5) Mémorise seulement les préférences, objectifs, contraintes, décisions et faits personnels utiles à l'avenir.
  6) Mets à jour ou supprime les informations obsolètes ou contradictoires.
     N'accumule pas un journal chronologique.
  7) N'inclus jamais de secrets, mots de passe, jetons, données bancaires ou informations temporaires.
  8) "memory" doit respecter la taille maximale suivante :
     {$this->settings->get('llm.longTermMemory.maxCharacters')} caractères.
  9) Si le contenu est vide, mets title="Nouvelle conversation", summary="" et conserve la mémoire actuelle.
EOF;
    }

    #[\Override]
    protected function provider(): AIProviderInterface
    {
        return new \App\Brain\Provider\OpenAI(
            baseUri: $this->settings->get('llm.openai.baseUri'),
            key: $this->settings->get('llm.openai.key'),
            model: $this->settings->get('llm.openai.modelSummary'),
            rawMimeTypes: $this->settings->get('llm.rawMimeTypes'),
        );
    }

    /**
     * @return array{title: string, summary: string, memory: string}
     */
    private function extractJsonContent(?string $content): array
    {
        try {
            $content ??= '';
            $startPos = strpos($content, '{');
            $endPos = strrpos($content, '}');

            if ($startPos !== false && $endPos !== false && $endPos >= $startPos) {
                $content = substr($content, $startPos, $endPos - $startPos + 1);
            }

            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException('The model returned an invalid summary JSON', 0, $exception);
        }

        if (! is_array($decoded)
            || ! is_string($decoded['title'] ?? null)
            || ! is_string($decoded['summary'] ?? null)
            || ! is_string($decoded['memory'] ?? null)) {
            throw new \RuntimeException('The model returned an invalid summary structure');
        }

        $title = trim($decoded['title']);
        $summary = trim($decoded['summary']);
        if ($title === '' || mb_strlen($title) > 80 || mb_strlen($summary) > 400) {
            throw new \RuntimeException('The model returned summary fields outside the allowed limits');
        }

        return ['title' => $title, 'summary' => $summary, 'memory' => $decoded['memory']];
    }
}
