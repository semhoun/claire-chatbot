<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\BrainRegistry;
use App\Brain\ChatHistory\UserChatHistory;
use App\Brain\LongTermMemory;
use App\Brain\LongTermMemoryRebuilder;
use App\Entity\File;
use App\Entity\User;
use App\Repository\AddonRepository;
use App\Enums\TelegramAction;
use App\Services\Audio\AudioServiceInterface;
use App\Services\Queue\QueueDoer;
use App\Services\Session\TelegramSession;
use App\Services\Session\InMemorySession;
use Doctrine\ORM\EntityManager;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Stream\Chunks\ReasoningChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolCallChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolResultChunk;
use NeuronAI\Chat\Messages\UserMessage;
use Phptg\BotApi\Constant\ParseMode;
use Phptg\BotApi\FailResult;
use Phptg\BotApi\TelegramBotApi;
use Phptg\BotApi\Type\Audio;
use Phptg\BotApi\Type\InputFile;
use Phptg\BotApi\Type\Message;
use Phptg\BotApi\Type\Update\Update;
use Phptg\BotApi\Type\Voice;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface as Logger;

class TelegramService implements QueueDoer
{
    public const array COMMANDS = [
        'start' => 'Démarrer une nouvelle conversation',
        'help' => "Afficher l'aide",
        'brain' => 'Voir ou changer de personnalité',
        'comfyui' => 'Voir ou changer le workflow ComfyUI',
    ];

    private const float CHAT_ACTION_REFRESH_INTERVAL = 4.0;

    private readonly TelegramSession $telegramSession;

    /** @var array<string, mixed>|null */
    private ?array $selection = null;

    private float $lastChatActionAt = 0.0;

    private ?int $lastChatActionChatId = null;

    private ?TelegramAction $telegramAction = null;

    private string $generationId = '';

    private ?int $deliveryTopicId = null;

    /** @var \Closure(string, callable(): void): void|null */
    private ?\Closure $deliveryCheckpoint = null;

    public function __construct(
        private readonly Logger $logger,
        private readonly BrainRegistry $brainRegistry,
        private readonly EntityManager $entityManager,
        private readonly Settings $settings,
        private readonly ComfyUIWorkflowRegistry $comfyUIWorkflowRegistry,
        private readonly Filesystem $filesystem,
        private readonly TelegramBotApi $telegramBotApi,
        private readonly TelegramMarkdown $telegramMarkdown,
        private readonly AudioServiceInterface $audioService,
        private readonly TelegramAudioService $telegramAudioService,
        private readonly TelegramChatActionHeartbeat $telegramChatActionHeartbeat,
        private readonly TelegramGeneration $telegramGeneration,
        private readonly ?SemanticMemoryRegistry $semanticMemoryRegistry = null,
        private readonly ?\App\Services\Queue\QueueDispatcherInterface $queueDispatcher = null,
    ) {
        $this->telegramSession = new TelegramSession($entityManager);
    }

    public static function make(ContainerInterface $container): self
    {
        return $container->get(self::class);
    }

    /** @param array<string, mixed> $payload */
    public function handle(array $payload): void
    {
        $updateJson = (string) ($payload['update_json'] ?? '');
        if ($updateJson === '') {
            return;
        }

        $this->selection = $payload['addons'] ?? [];
        try {
            $this->processUpdate(Update::fromJson($updateJson));
        } finally {
            $this->selection = null;
        }
    }

    /** @return array<string, mixed> */
    public function captureUpdate(Update $update): array
    {
        $message = $update->message;
        if ($message?->from === null || (str_starts_with($message->text ?? '', '/')
            && explode(' ', $message->text)[0] !== '/start') || ! $this->manageSession((string) $message->from->id)) {
            return [];
        }

        try {
            return $this->captureAddons();
        } catch (AddonUnavailable) {
            // Journal the rejection like any other update, including Telegram redeliveries.
            return [];
        }
    }

    /** @return array<string, mixed> */
    public function captureAddons(): array
    {
        return $this->addons()->capture($this->telegramSession->all());
    }

    private function addons(): QueuedAddons
    {
        return new QueuedAddons($this->brainRegistry, $this->comfyUIWorkflowRegistry, $this->settings);
    }

    private function loadAgent(string $threadId): \App\Brain\Agent|\App\Brain\RagBrain
    {
        $session = new InMemorySession($this->telegramSession->all());
        $session->set('threadId', $threadId);
        return $this->addons()->load($this->selection ?? $this->captureAddons(), $session, $threadId);
    }

    private function notifyGenerationFailure(int $chatId, ?\Throwable $error): void
    {
        if ($error instanceof AddonUnavailable) {
            $this->sendMessage($chatId, AddonUnavailable::MESSAGE . ' /brain ou /comfyui');
            return;
        }

        $this->sendFailureNotice($chatId);
    }

    /**
     * Terminal queue hook; ordinary retry/defer paths never send this notice.
     *
     * @param array<string, mixed> $payload
     */
    public function failed(array $payload): void
    {
        $message = null;
        if (isset($payload['update_json'])) {
            $update = Update::fromJson((string) $payload['update_json']);
            $message = $update->message;
            if (! $message instanceof Message || ! $message->from instanceof \Phptg\BotApi\Type\User
                || (str_starts_with($message->text ?? '', '/') && $message->text !== '/start')) {
                return;
            }

            if ($message->text === null && ! $this->hasAudio($message)
                && ! $this->hasPhoto($message) && ! $this->hasDocument($message)) {
                return;
            }

            $sessionId = (string) $message->from->id;
            $chatId = $message->chat->id;
            $generationId = 'update:' . $update->updateId;
        } else {
            if (($payload['generationId'] ?? '') === '') {
                return;
            }

            $sessionId = (string) ($payload['telegramUserId'] ?? '');
            $chatId = (int) $sessionId;
            $generationId = 'job:' . ($payload['generationId'] ?? '');
        }

        if ($sessionId === '' || $chatId === 0) {
            return;
        }

        $chatThreadLock = new ChatThreadLock(
            $this->entityManager->getConnection()->getNativeConnection(),
            'telegram-session',
            $sessionId
        );
        try {
            if (! $this->manageSession($sessionId)) {
                return;
            }

            $this->telegramGeneration->fail(
                (string) $this->telegramSession->get(Auth::USERID),
                (string) ($this->telegramSession->get('threadId') ?: uniqid(UserChatHistory::CHAT_TELEGRAM, true)),
                $generationId,
                ['sessionId' => $sessionId, 'chatId' => $chatId],
                fn () => $this->sendFailureNotice($chatId),
                preserveStoppedInput: function (string $threadId) use ($message, $generationId): void {
                    $text = $message->text ?? $message->caption ?? '';
                    if ($text === '') {
                        return;
                    }

                    $id = TelegramJournal::id(
                        explode(':', (string) $this->settings->get('telegram.bot_token'), 2)[0],
                        $generationId
                    );
                    new UserChatHistory(
                        $this->telegramSession,
                        $this->entityManager->getConnection()->getNativeConnection(),
                        threadId: $threadId
                    )
                        ->addMessage(new UserMessage($text)
                            ->addMetadata('timestamp', new \DateTimeImmutable()->format(\DateTimeInterface::ATOM))
                            ->addMetadata('claire_submission_id', 'user-' . $id)
                            ->addMetadata('generation_stopped', true));
                },
                notifyStopped: function (array $notification) use ($chatId): void {
                    $topicId = (int) ($notification['messageThreadId'] ?? 0);
                    $this->deliveryTopicId = $topicId === 0 ? null : $topicId;
                    try {
                        $this->sendMessage((int) ($notification['chatId'] ?? $chatId), 'Génération arrêtée.');
                    } finally {
                        $this->deliveryTopicId = null;
                    }
                }
            );
        } finally {
            $chatThreadLock->release();
        }
    }

    /**
     * Update a user setting.
     */
    public function updateUserSetting(string $key, mixed $value): bool
    {
        $this->telegramSession->ensureLoaded();

        if ($key === 'brain_avatar') {
            $brain = (string) $value;
            if ($brain === 'reset') {
                $brain = $this->settings->get('session.defaultParams.brain_avatar');
            }

            return $this->selectAddon($key, $brain, $this->brainRegistry->instanceId($brain));
        }

        if ($key === 'comfyui_workflow' && $this->comfyUIWorkflowRegistry->isEnabled()) {
            $workflow = (string) $value;
            return $this->selectAddon($key, $workflow, $this->comfyUIWorkflowRegistry->instanceId($workflow));
        }

        if ($key === LongTermMemory::SESSION_KEY && is_bool($value)) {
            $this->telegramSession->set(LongTermMemory::SESSION_KEY, $value);

            $userId = (string) $this->telegramSession->get(Auth::USERID, '');
            $user = $this->entityManager->getRepository(User::class)->find($userId);
            if ($user instanceof User) {
                $params = $user->getParams() ?? [];
                $params[LongTermMemory::SESSION_KEY] = $value;
                $user->setParams($params);
            }

            $this->telegramSession->save();

            return true;
        }

        if ($key === AudioServiceInterface::VOICE_SESSION_KEY && is_string($value)) {
            if (! $this->audioService->isAllowedVoice($value)) {
                return false;
            }

            $this->telegramSession->set(AudioServiceInterface::VOICE_SESSION_KEY, $value);
            $userId = (string) $this->telegramSession->get(Auth::USERID, '');
            $user = $this->entityManager->getRepository(User::class)->find($userId);
            if ($user instanceof User) {
                $params = $user->getParams() ?? [];
                $params[AudioServiceInterface::VOICE_SESSION_KEY] = $value;
                $user->setParams($params);
            }

            $this->telegramSession->save();

            return true;
        }

        return false;
    }

    private function selectAddon(string $key, string $slug, ?string $instanceId): bool
    {
        return $instanceId !== null && AddonRepository::selectActive(
            $this->entityManager->getConnection(), $instanceId,
            function () use ($key, $slug): void {
                $this->telegramSession->set($key, $slug);
                $this->telegramSession->save();
            },
        );
    }

    public function rebuildLongTermMemory(): void
    {
        $this->telegramSession->ensureLoaded();

        if ($this->telegramSession->get(LongTermMemory::SESSION_KEY, false) !== true) {
            throw new \RuntimeException('Long-term memory is disabled');
        }

        new LongTermMemoryRebuilder(
            connection: $this->entityManager->getConnection(),
            settings: $this->settings,
            session: $this->telegramSession,
        )->rebuild();
    }

    /**
     * Start a new chat for a user and send welcome message.
     */
    public function startNewChat(int $telegramChatId, ?string $generationId = null): void
    {
        $this->telegramSession->ensureLoaded();

        $this->telegramGeneration->run(
            (string) $this->telegramSession->get(Auth::USERID),
            uniqid(UserChatHistory::CHAT_TELEGRAM, true),
            $generationId ?? $this->generationId,
            function (string $threadId): string {
                $agent = $this->loadAgent($threadId);
                $this->telegramSession->set('threadId', $threadId);
                $this->telegramSession->save();

                $text = $agent->getOpeningText();
                $agent->getUserChatHistory()->initializeWithOpeningMessage(
                    new AssistantMessage($text)
                        ->addMetadata('timestamp', new \DateTimeImmutable()->format(\DateTimeInterface::ATOM)),
                    false,
                );
                return $text;
            },
            fn (string $text, callable $checkpoint) => $this->deliverChatResponse($telegramChatId, $text, $checkpoint),
            notification: ['chatId' => $telegramChatId, 'sessionId' => (string) $this->telegramSession->get('telegram_id')],
            notifyFailure: fn (?\Throwable $error = null) => $this->notifyGenerationFailure($telegramChatId, $error),
        );
    }

    /** @param array<string, mixed> $addons */
    public function startNewChatForUser(string $telegramUserId, string $generationId, array $addons): void
    {
        if ($generationId === '') {
            throw new \App\Services\Queue\NonRetryableJobException('Stable Telegram generation ID is required');
        }

        $chatThreadLock = new ChatThreadLock(
            $this->entityManager->getConnection()->getNativeConnection(),
            'telegram-session',
            $telegramUserId,
        );
        try {
            if (! $this->manageSession($telegramUserId)) {
                throw new \App\Services\Queue\NonRetryableJobException('Unknown Telegram user');
            }

            $this->selection = $addons;
            $this->startNewChat((int) $telegramUserId, 'job:' . $generationId);
        } finally {
            $this->selection = null;
            $chatThreadLock->release();
        }
    }

    public function processUpdate(Update $update): void
    {
        $message = $update->message;
        if (! $message instanceof \Phptg\BotApi\Type\Message) {
            return;
        }

        $telegramChatId = $message->chat->id ?? null;
        if ($telegramChatId === 0) {
            return;
        }

        try {
            $this->generationId = 'update:' . $update->updateId;
            $this->handleMessage($telegramChatId, $message);
        } catch (\Throwable $throwable) {
            $this->logger->error('Telegram update processing error: ' . $throwable->getMessage(), [
                'exception' => $throwable,
                'update_id' => $update->updateId,
            ]);
            throw $throwable;
        } finally {
            $this->generationId = '';
        }
    }

    public function manageSession(string $telegramUserId): bool
    {
        $this->telegramSession->load($telegramUserId);
        $this->telegramSession->set('telegram_id', $telegramUserId);
        if ($this->telegramSession->get(Auth::AUTHENTICATED, false) === true) {
            return true;
        }

        $user = $this->entityManager->getRepository(User::class)->findByTelegramId($telegramUserId);
        if ($user === null) {
            return false;
        }

        // Set user session data
        $this->telegramSession->set(Auth::USERID, $user->getId());
        $this->telegramSession->set(Auth::AUTHENTICATED, true);
        $this->telegramSession->set(Auth::USERINFO, [
            'firstName' => $user->getFirstName(),
            'lastName' => $user->getLastName(),
            'email' => $user->getEmail(),
            'displayName' => trim($user->getFirstName() . ' ' . $user->getLastName()),
        ]);

        // Copy preferences while the account still protects its addon references.
        return $this->entityManager->getConnection()->transactional(function () use ($user): bool {
            $this->entityManager->getConnection()->executeStatement(
                'UPDATE account SET id = id WHERE id = ?', [$user->getId()],
            );
            $this->entityManager->refresh($user);
            $this->initializePreferences($user);
            $this->telegramSession->save();
            return true;
        });
    }

    private function initializePreferences(User $user): void
    {
        foreach ($user->getParams() ?? [] as $key => $value) {
            if ($this->telegramSession->get($key) === null) {
                $this->telegramSession->set($key, $value);
            }
        }

        // setDefaultSessionParams
        foreach ($this->settings->get('session.defaultParams') as $key => $value) {
            if (! $this->telegramSession->has($key)) {
                $this->telegramSession->set($key, $value);
            }
        }

        $this->telegramSession->set('threadId', null);
    }

    private function currentBrain(): string
    {
        $brain = (string) $this->telegramSession->get('brain_avatar');
        return $brain !== '' ? $brain : (string) $this->settings->get('session.defaultParams.brain_avatar', '');
    }

    private function currentWorkflow(): string
    {
        $workflow = (string) $this->telegramSession->get(ComfyUIWorkflowRegistry::SESSION_KEY);
        return $workflow !== '' ? $workflow : ($this->comfyUIWorkflowRegistry->getDefaultSlug() ?? '');
    }

    public function selectionError(): ?string
    {
        if (! $this->brainRegistry->has($this->currentBrain())) {
            return 'Assistant indisponible. Choisissez un autre assistant.';
        }

        if ($this->comfyUIWorkflowRegistry->isEnabled()) {
            $workflow = $this->currentWorkflow();
            if ($workflow !== '' && ! $this->comfyUIWorkflowRegistry->has($workflow)) {
                return 'Workflow indisponible. Choisissez un autre workflow.';
            }
        }

        return null;
    }

    /**
     * Retrieve user settings based on the provided Telegram user ID.
     *
     * @param string $telegramUserId The unique identifier of the Telegram user.
     *
     * @return array<string, mixed>|null An associative array containing the user settings, or null if no settings are available.
     */
    public function getUserSettings(string $telegramUserId): ?array
    {
        $this->telegramSession->ensureLoaded();

        $settings = [
            'brain_avatar' => $this->currentBrain(),
            LongTermMemory::SESSION_KEY => $this->telegramSession->get(
                LongTermMemory::SESSION_KEY,
                false
            ),
        ];

        if ($this->comfyUIWorkflowRegistry->isEnabled()) {
            $settings['comfyui_workflow'] = $this->currentWorkflow();
        }

        $settings[AudioServiceInterface::VOICE_SESSION_KEY] = $this->audioService->resolveVoice($this->storedAudioVoice());

        return $settings;
    }

    private function storedAudioVoice(): ?string
    {
        $voice = $this->telegramSession->get(AudioServiceInterface::VOICE_SESSION_KEY);

        return is_string($voice) ? $voice : null;
    }

    /**
     * Sends a message to a specific Telegram chat.
     *
     * @param int $telegramChatId The ID of the Telegram chat where the message will be sent.
     * @param string $text The text content of the message to be sent.
     */
    public function sendFailureNotice(int $telegramChatId): void
    {
        $result = $this->telegramBotApi->sendMessage(
            text: 'Désolé, une erreur est survenue lors du traitement de votre message. Veuillez le renvoyer.',
            chatId: $telegramChatId
        );
        if ($result instanceof FailResult) {
            throw new \RuntimeException('Telegram rejected failure notification');
        }
    }

    public function sendMessage(int $telegramChatId, string $text): void
    {
        $text = trim($text);
        if ($text === '') {
            return;
        }

        try {
            $formattedText = $this->formatForTelegram($text);
            $chunks = $this->splitMessage($formattedText);
            foreach ($chunks as $index => $chunk) {
                $send = function () use ($telegramChatId, $chunk): void {
                    $result = $this->telegramBotApi->sendMessage(
                        text: $chunk,
                        chatId: $telegramChatId,
                        messageThreadId: $this->deliveryTopicId,
                        parseMode: ParseMode::MARKDOWN_V2
                    );
                    if ($result instanceof FailResult) {
                        $this->logger->error('Failed to send message chunk', ['chatId' => $telegramChatId, 'chunk' => $chunk, 'error' => $result]);
                        throw new \RuntimeException('Telegram rejected a message chunk');
                    }
                };
                if ($this->deliveryCheckpoint instanceof \Closure) {
                    ($this->deliveryCheckpoint)('text:' . hash('sha256', $text) . ':' . $index, $send);
                } else {
                    $send();
                }
            }
        } catch (\Throwable $throwable) {
            $msg = 'Failed to send message: ' . $throwable->getMessage();
            $this->logger->error($msg);
            throw $throwable;
        }
    }

    private function handleMessage(int $telegramChatId, Message $message): void
    {
        $telegramUserId = (string) $message->from->id;
        // Serialize session thread selection too, including the first message and /start.
        // Keep the RAII lock alive until this method exits, including early returns.
        $chatThreadLock = new ChatThreadLock(
            $this->entityManager->getConnection()->getNativeConnection(),
            'telegram-session',
            $telegramUserId,
        );
        if (! $this->manageSession($telegramUserId)) {
            $this->sendMessage($telegramChatId, "Je ne vous reconnais pas, merci d'ajouter votre id " . $telegramUserId . " sur l'interface web");
            return;
        }

        $this->processMessageByType($telegramChatId, $message);
        $this->telegramSession->flush();
    }

    private function handlePhoto(int $telegramChatId, Message $message): void
    {
        $photos = $message->photo;

        if ($photos === null || $photos === []) {
            return;
        }

        $photo = $photos[count($photos) - 1];
        $fileId = $photo->fileId;

        $this->processChatMessage($telegramChatId, function (?callable $stopRequested = null) use (
            $fileId,
            $message,
        ): string {
            $file = $this->telegramBotApi->getFile(fileId: $fileId);
            if ($file instanceof FailResult) {
                throw new \RuntimeException('Telegram could not resolve the image file');
            }

            if ($stopRequested !== null && $stopRequested()) {
                throw new \RuntimeException('Media preparation stopped');
            }

            $imageContent = $this->telegramBotApi->downloadFile($file)->getBody();
            if ($stopRequested !== null && $stopRequested()) {
                throw new \RuntimeException('Media preparation stopped');
            }

            $localPath = sprintf('telegram/%s/', $this->telegramSession->get(Auth::USERID)) . uniqid('photo_', true) . '.jpg';
            $this->filesystem->write($localPath, $imageContent);

            $caption = $message->caption ?? 'Décris cette image';

            return "[Image: {$localPath}]\n\n{$caption}";
        }, memoryText: $message->caption ?? '');
    }

    private function handleDocument(int $telegramChatId, Message $message): void
    {
        $document = $message->document;

        if (! $document instanceof \Phptg\BotApi\Type\Document) {
            return;
        }

        $fileId = $document->fileId;
        $fileName = $document->fileName ?? 'document';
        $mimeType = $document->mimeType ?? 'application/octet-stream';

        $this->processChatMessage($telegramChatId, function (?callable $stopRequested = null) use (
            $fileId,
            $fileName,
            $mimeType,
            $message,
        ): string {
            $file = $this->telegramBotApi->getFile(fileId: $fileId);
            if ($file instanceof FailResult) {
                throw new \RuntimeException('Telegram could not resolve the document file');
            }

            if ($stopRequested !== null && $stopRequested()) {
                throw new \RuntimeException('Media preparation stopped');
            }

            $fileContent = $this->telegramBotApi->downloadFile($file)->getBody();
            if ($stopRequested !== null && $stopRequested()) {
                throw new \RuntimeException('Media preparation stopped');
            }

            $extension = pathinfo($fileName, PATHINFO_EXTENSION);
            $localPath = sprintf('telegram/%s/', $this->telegramSession->get(Auth::USERID)) . uniqid('doc_', true) . '.' . $extension;
            $this->filesystem->write($localPath, $fileContent);

            $caption = $message->caption ?? 'Analyse ce document';

            return "[Document: {$localPath} ({$mimeType})]\n\n{$caption}";
        }, memoryText: $message->caption ?? '');
    }

    private function processMessageByType(int $telegramChatId, Message $message): void
    {
        if ($this->hasAudio($message)) {
            $this->handleAudio($telegramChatId, $message);
            return;
        }

        if ($this->hasPhoto($message)) {
            $this->handlePhoto($telegramChatId, $message);
            return;
        }

        if ($this->hasDocument($message)) {
            $this->handleDocument($telegramChatId, $message);
            return;
        }

        $text = $message->text;
        if ($text === null) {
            $this->sendMessage(
                $telegramChatId,
                'Je ne peux traiter que du texte, de l’audio, des photos et des documents.',
            );
            return;
        }

        $this->processTextMessage($telegramChatId, $text);
    }

    private function handleAudio(int $telegramChatId, Message $message): void
    {
        if (! $this->audioService->isAvailable()) {
            $this->sendMessage($telegramChatId, 'La fonction audio n’est pas configurée.');
            return;
        }

        $audio = $message->voice ?? $message->audio;
        if (! $audio instanceof Voice && ! $audio instanceof Audio) {
            return;
        }

        $this->processChatMessage(
            $telegramChatId,
            fn (): string => $this->telegramAudioService->transcribe($audio),
            voiceResponse: true,
        );
    }

    private function hasPhoto(Message $message): bool
    {
        return $message->photo !== null && $message->photo !== [];
    }

    private function hasDocument(Message $message): bool
    {
        return $message->document instanceof \Phptg\BotApi\Type\Document;
    }

    private function hasAudio(Message $message): bool
    {
        return $message->voice instanceof Voice || $message->audio instanceof Audio;
    }

    private function processTextMessage(int $telegramChatId, string $text): void
    {
        if (! str_starts_with($text, '/')) {
            $this->processChatMessage($telegramChatId, $text);
            return;
        }

        $handled = $this->handleCommand($telegramChatId, $text);
        if (! $handled) {
            $this->sendMessage($telegramChatId, 'Commande inconnue');
        }
    }

    private function handleCommand(int $telegramChatId, string $text): bool
    {
        $parts = explode(' ', $text);
        $command = substr(array_shift($parts), 1);

        if (! isset(self::COMMANDS[$command])) {
            return false;
        }

        $method = match ($command) {
            'start' => 'startNewChat',
            'help' => 'cmdHelp',
            'brain' => 'cmdBrain',
            'comfyui' => 'cmdComfyui',
        };

        if ($command === 'start') {
            $this->startNewChat($telegramChatId);
        } else {
            $this->$method($telegramChatId, $parts);
        }

        return true;
    }

    private function sendChatAction(
        int $telegramChatId,
        TelegramAction $telegramAction,
        bool $force = false,
    ): void {
        $now = hrtime(true) / 1_000_000_000;
        if (! $this->shouldSendChatAction(
            $telegramChatId,
            $telegramAction,
            $now,
            $force,
        )) {
            return;
        }

        $this->lastChatActionAt = $now;
        $this->lastChatActionChatId = $telegramChatId;
        $this->telegramAction = $telegramAction;

        $res = $this->telegramBotApi->sendChatAction(
            $telegramChatId,
            $telegramAction->value,
        );
        if ($res instanceof FailResult) {
            $this->logger->error('Failed to send chat action', [
                'chatId' => $telegramChatId,
                'error' => $res,
            ]);
        }
    }

    private function shouldSendChatAction(
        int $telegramChatId,
        TelegramAction $telegramAction,
        float $now,
        bool $force,
    ): bool {
        return $force
            || $this->lastChatActionChatId !== $telegramChatId
            || $this->telegramAction !== $telegramAction
            || $now - $this->lastChatActionAt >= self::CHAT_ACTION_REFRESH_INTERVAL;
    }

    private function processChatMessage(
        int $telegramChatId,
        string|callable $text,
        bool $voiceResponse = false,
        ?string $memoryText = null,
    ): void {
        $threadId = (string) $this->telegramSession->get('threadId', '');
        $userId = (string) $this->telegramSession->get(Auth::USERID);
        $id = TelegramJournal::id(
            explode(':', (string) $this->settings->get('telegram.bot_token'), 2)[0],
            $this->generationId
        );
        $turn = (object) [
            'threadId' => $threadId, 'messages' => [], 'streamedText' => '', 'assistantText' => '',
            'userText' => $memoryText ?? (is_string($text) ? $text : ''),
            'userMessageId' => 'user-' . $id, 'assistantMessageId' => 'assistant-' . $id,
        ];
        $semanticDocumentId = null;
        $this->telegramGeneration->run(
            $userId,
            $threadId !== '' ? $threadId : uniqid(UserChatHistory::CHAT_TELEGRAM, true),
            $this->generationId,
            function (string $threadId, callable $guard, string $preparedText, ?callable $stopRequested = null) use (
                $telegramChatId,
                $turn,
                $voiceResponse,
                $memoryText,
            ): string {
                $turn->threadId = $threadId;
                if ($voiceResponse && $memoryText === null) {
                    $turn->userText = $preparedText;
                }

                if (! $this->telegramSession->get('threadId')) {
                    $this->telegramSession->set('threadId', $threadId);
                    $this->telegramSession->save();
                }

                return $this->generateChatResponse(
                    $telegramChatId,
                    $preparedText,
                    $threadId,
                    $guard,
                    $stopRequested,
                    $turn,
                );
            },
            function (
                string $responseText,
                callable $checkpoint,
                bool $stopped,
                array $notification,
                callable $voicePlan,
            ) use (
                $telegramChatId,
                $voiceResponse,
            ): void {
                $topicId = (int) ($notification['messageThreadId'] ?? 0);
                $this->deliveryTopicId = $topicId === 0 ? null : $topicId;
                try {
                    $this->deliverChatResponse(
                        (int) ($notification['chatId'] ?? $telegramChatId),
                        $responseText,
                        $checkpoint,
                        $voiceResponse && ! $stopped,
                        $stopped,
                        $voicePlan,
                    );
                } finally {
                    $this->deliveryTopicId = null;
                }
            },
            notification: ['chatId' => $telegramChatId, 'sessionId' => (string) $this->telegramSession->get('telegram_id')],
            notifyFailure: fn (?\Throwable $error = null) => $this->notifyGenerationFailure($telegramChatId, $error),
            prepare: function (?callable $stopRequested = null) use ($text): string {
                if (! is_string($text) && $this->selection !== null) {
                    $this->addons()->checkMediaSelection($this->selection);
                }

                return is_string($text) ? $text : $text($stopRequested);
            },
            preserveStoppedInput: function (string $threadId, mixed $prepared) use ($text, $turn, $memoryText): void {
                $turn->threadId = $threadId;
                if (! $this->telegramSession->get('threadId')) {
                    $this->telegramSession->set('threadId', $threadId);
                    $this->telegramSession->save();
                }

                $accepted = is_string($prepared) ? $prepared : (is_string($text) ? $text : ($memoryText ?? ''));
                if ($accepted !== '') {
                    $turn->messages = [new UserMessage($accepted)
                        ->addMetadata('timestamp', new \DateTimeImmutable()->format(\DateTimeInterface::ATOM))
                        ->addMetadata('claire_submission_id', $turn->userMessageId),
                    ];
                }
            },
            onBegin: function (\Doctrine\DBAL\Connection $connection, string $turnId) use ($userId): void {
                if ($this->settings->get('llm.semanticMemory.enabled', false) === true) {
                    $this->semanticMemoryRegistry?->captureTurn($userId, $turnId);
                }
            },
            onComplete: function (\Doctrine\DBAL\Connection $connection, string $turnId, string $status) use (
                $turn,
                $userId,
                &$semanticDocumentId,
            ): ?string {
                if ($status === 'stopped') {
                    if ($turn->messages !== []) {
                        $userChatHistory = new UserChatHistory(
                            $this->telegramSession,
                            $this->entityManager->getConnection()->getNativeConnection(),
                            threadId: $turn->threadId
                        );
                        $userChatHistory->persistStoppedTurn($turn->messages, $turn->assistantMessageId, $turnId);
                    }

                    return $turn->streamedText;
                }

                if ($this->settings->get('llm.semanticMemory.enabled', false) === true) {
                    $semanticDocumentId = $this->semanticMemoryRegistry?->recordSucceededTurn(
                        $userId,
                        $turnId,
                        $turn->userMessageId,
                        $turn->assistantMessageId,
                        $turn->userText,
                        $turn->assistantText
                    );
                }

                return null;
            },
        );
        if ($semanticDocumentId !== null && $this->queueDispatcher instanceof \App\Services\Queue\QueueDispatcherInterface) {
            try {
                $this->queueDispatcher->dispatch(
                    \App\Job\SemanticMemory\IndexTurnJob::class,
                    ['userId' => $userId, 'documentId' => $semanticDocumentId],
                    (string) $this->settings->get('queue.defaultQueue'),
                );
            } catch (\Throwable $enqueueError) {
                $this->logger->warning('Semantic indexing enqueue failed', ['error' => $enqueueError::class]);
            }
        }
    }

    private function generateChatResponse(
        int $telegramChatId,
        string $text,
        string $threadId,
        callable $guard,
        ?callable $stopRequested = null,
        ?\stdClass $turn = null,
    ): string {
        $guard();
        $this->logger->info('Generating chat response for chat ID: ' . $telegramChatId, ['text' => $text, 'threadId' => $threadId]);
        $userMessage = new UserMessage($text);
        $userMessage->addMetadata('timestamp', new \DateTimeImmutable()->format(\DateTimeInterface::ATOM));
        if ($turn instanceof \stdClass) {
            $userMessage->addMetadata('claire_submission_id', $turn->userMessageId);
            $userMessage->addMetadata('semantic_query', $turn->userText);
            $turn->messages = [$userMessage];
        }

        $token = $stopRequested === null ? null : new GenerationStopToken($stopRequested);
        if ($token?->isRequested()) {
            return '';
        }

        $agent = $this->loadAgent($threadId);
        $this->sendChatAction($telegramChatId, TelegramAction::TEXT, force: true);
        if ($token instanceof \App\Services\GenerationStopToken) {
            $provider = $agent->getProvider();
            if (method_exists($provider, 'getHttpClient') && method_exists($provider, 'setHttpClient')) {
                $provider = clone $provider;
                $provider->setHttpClient($token->httpClient($provider->getHttpClient()));
            }

            $agent->setAiProvider($provider);
        }

        return $this->telegramChatActionHeartbeat->run(
            $telegramChatId,
            TelegramAction::TEXT,
            function () use ($agent, $userMessage, $telegramChatId, $guard, $token, $turn): string {
                $guard();
                $stream = $token instanceof \App\Services\GenerationStopToken ? new GenerationExecution($token)->stream($agent, $userMessage, $guard)
                    : $agent->stream($userMessage);
                $streamedMessages = [];
                $guard();
                foreach ($stream as $chunk) {
                    $guard();
                    if ($chunk instanceof TextChunk && ! $chunk instanceof ReasoningChunk) {
                        $streamedMessages[$chunk->messageId] = ($streamedMessages[$chunk->messageId] ?? '') . $chunk->content;
                        if ($turn instanceof \stdClass) {
                            $turn->streamedText .= $chunk->content;
                        }
                    }

                    $action = $this->resolveChunkAction($chunk);
                    if ($action instanceof \App\Enums\TelegramAction) {
                        $this->sendChatAction($telegramChatId, $action);
                    }

                    // Sending the activity update may outlive the SQL connection.
                    $guard();
                }

                $result = $stream->getReturn();
                if ($result instanceof GenerationExecutionResult) {
                    if ($turn instanceof \stdClass) {
                        $turn->messages = $result->messages;
                    }

                    if ($result->stopped) {
                        return implode('', $streamedMessages);
                    }

                    $state = $result->state;
                } else {
                    $state = $result;
                    if ($turn instanceof \stdClass) {
                        $turn->messages = $state->getSteps();
                    }
                }

                if ($state === null) {
                    throw new \UnexpectedValueException('Telegram generation completed without state');
                }

                if ($state->isInterrupted()) {
                    throw new \UnexpectedValueException('Unexpected workflow suspension during Telegram generation');
                }

                $agentMessage = $state->getMessage();
                if ($agentMessage === null) {
                    throw new \UnexpectedValueException('Telegram generation completed without an assistant message');
                }

                if ($agentMessage->getMetadata('stop_reason') === \NeuronAI\HttpClient\StoppableHttpClient::STOP_REASON) {
                    throw new \UnexpectedValueException('Stopped Telegram stream requires durable stop finalization');
                }

                $streamedMessages[$agentMessage->getId()] = $agentMessage->getContent() ?? '';
                if ($turn instanceof \stdClass) {
                    $turn->assistantText = trim(
                        preg_replace('/@@GENERATED@@[^@]+@@/', '', $agentMessage->getContent() ?? '') ?? '',
                    );
                    $agent->getUserChatHistory()->identifyLastAssistantMessage($turn->assistantMessageId);
                }

                return implode('', $streamedMessages);
            }
        );
    }

    private function resolveChunkAction(mixed $chunk): ?TelegramAction
    {
        if ($chunk instanceof ToolCallChunk || $chunk instanceof ToolResultChunk) {
            return $this->resolveToolChunkAction($chunk);
        }

        if ($chunk instanceof ReasoningChunk || $chunk instanceof TextChunk) {
            return TelegramAction::TEXT;
        }

        return null;
    }

    private function resolveToolChunkAction(ToolCallChunk|ToolResultChunk $chunk): TelegramAction
    {
        return $chunk->tool->getName() === 'generate_image'
            ? TelegramAction::GENERATE
            : TelegramAction::TEXT;
    }

    /** @param callable(string, callable(): void): void $checkpoint */
    private function deliverChatResponse(
        int $telegramChatId,
        string $responseText,
        callable $checkpoint,
        bool $voiceResponse = false,
        bool $stopped = false,
        ?callable $voicePlan = null,
    ): void {
        $this->deliveryCheckpoint = \Closure::fromCallable($checkpoint);
        try {
            if ($stopped) {
                // This is a delivery notice, not a fabricated assistant history message.
                $checkpoint('text', fn () => $this->sendMessage(
                    $telegramChatId,
                    $responseText !== '' ? $responseText . "\n\nGénération arrêtée." : 'Génération arrêtée.'
                ));
                return;
            }

            $checkpoint('text', fn () => $this->sendChatResponse($telegramChatId, $responseText));
            if ($voiceResponse) {
                $this->telegramAudioService->sendResponse(
                    $telegramChatId,
                    $responseText,
                    $this->storedAudioVoice(),
                    $checkpoint,
                    $voicePlan,
                );
            }
        } finally {
            $this->deliveryCheckpoint = null;
        }
    }

    private function sendChatResponse(int $telegramChatId, string $responseText): void
    {
        $fileIds = $this->extractFileIds($responseText);
        if ($fileIds !== []) {
            $this->handleFileResponse($telegramChatId, $responseText, $fileIds);
            return;
        }

        $this->sendMessage($telegramChatId, $responseText);
    }

    /**
     * Format text for Telegram MarkdownV2.
     * Converts markdown to MarkdownV2 format, falling back to escaped plain text on failure.
     */
    private function formatForTelegram(string $text): string
    {
        try {
            return $this->telegramMarkdown->convertToMarkdownV2($text);
        } catch (\Throwable $throwable) {
            $this->logger->warning('Markdown conversion failed, falling back to escaped text: ' . $throwable->getMessage());
            $specialChars = '_*[]()~`>#+-=|{}!.';

            return addcslashes($text, $specialChars . '\\');
        }
    }

    /**
     * @return array<int, string>
     */
    private function splitMessage(string $text, int $maxLength = 4096): array
    {
        if (strlen($text) <= $maxLength) {
            return [$text];
        }

        $chunks = [];
        while (strlen($text) > $maxLength) {
            $splitAt = strrpos(substr($text, 0, $maxLength), "\n");
            if ($splitAt === false) {
                $splitAt = $maxLength;
            }

            $chunks[] = substr($text, 0, $splitAt);
            $text = substr($text, $splitAt + 1);
        }

        if ($text !== '') {
            $chunks[] = $text;
        }

        return $chunks;
    }

    /**
     * Extract file ids from text matching pattern.
     *
     * @return array<int, string>
     */
    private function extractFileIds(string $content): array
    {
        if (preg_match_all(File::GENERATED_FILE_PATTERN, $content, $matches, PREG_SET_ORDER) === false) {
            return [];
        }

        return array_map(
            static fn (array $match): string => str_replace(['"', "'"], ['', ''], $match[2]),
            $matches
        );
    }

    /**
     * Handle response containing files by sending them with captions.
     *
     * @param array<int, string> $fileIds
     */
    private function handleFileResponse(int $telegramChatId, string $responseText, array $fileIds): void
    {
        $appUserId = (string) $this->telegramSession->get(Auth::USERID);

        // Remove file paths from text to create caption
        $caption = preg_replace(File::GENERATED_FILE_PATTERN, '', $responseText);

        // Send each file
        $fileCount = count($fileIds);
        foreach ($fileIds as $index => $fileId) {
            $isLast = $index === $fileCount - 1;
            // Only add caption to the last file, or if there's only one file
            $fileCaption = $isLast || $fileCount === 1 ? $caption : null;

            $send = function () use ($telegramChatId, $fileId, $fileCaption, $appUserId): void {
                if ($appUserId === '' || $appUserId === '0') {
                    throw new \RuntimeException('Generated Telegram file is missing');
                }

                $file = $this->entityManager->getRepository(File::class)->findOneBy([
                    'fileId' => $fileId,
                    'user' => $appUserId,
                ]);
                if ($file === null) {
                    $this->logger->error('File not found for ID: ' . $fileId);
                    throw new \RuntimeException('Generated Telegram file is missing');
                }

                if ($file->fileType() === File::FILE_TYPE_IMAGE) {
                    $this->sendPhoto($telegramChatId, $file, $fileCaption);
                } elseif ($file->fileType() === File::FILE_TYPE_AUDIO) {
                    $this->sendAudio($telegramChatId, $file, $fileCaption);
                } else {
                    $this->sendDocument($telegramChatId, $file, $fileCaption);
                }
            };
            if ($this->deliveryCheckpoint instanceof \Closure) {
                // Use the original response and occurrence, never the remaining files.
                $key = 'file:' . hash('sha256', $responseText) . ':' . $index . ':' . $fileId;
                ($this->deliveryCheckpoint)($key, $send);

                // Confirm the upload before delivering separately checkpointed text chunks.
                $formattedCaption = $this->formatCaption($fileCaption);
                if ($formattedCaption !== null && ! $this->shouldSendWithCaption($formattedCaption)) {
                    $this->sendMessage($telegramChatId, $formattedCaption);
                }
            } else {
                $send();
            }
        }
    }

    private function sendAudio(int $telegramChatId, File $file, ?string $caption = null): void
    {
        try {
            $this->sendChatAction($telegramChatId, TelegramAction::VOICE);
            $tempFile = $this->prepareTempFile(
                $file->getFilePath(),
                'fichier audio',
            );
            if ($tempFile === null) {
                return;
            }

            $formattedCaption = $this->formatCaption($caption);
            $inputFile = new InputFile($tempFile, $file->getFilename());
            if ($this->shouldSendWithCaption($formattedCaption)) {
                $result = $this->telegramBotApi->sendAudio(
                    audio: $inputFile,
                    chatId: $telegramChatId,
                    caption: $formattedCaption,
                    parseMode: ParseMode::MARKDOWN_V2,
                );
                $formattedCaption = null;
            } else {
                $result = $this->telegramBotApi->sendAudio(
                    audio: $inputFile,
                    chatId: $telegramChatId,
                );
            }

            $this->handleFileSendResult(
                $result,
                $telegramChatId,
                $file->getFilePath(),
                $formattedCaption,
                'fichier audio',
            );
        } catch (\Throwable $throwable) {
            $this->handleFileSendError(
                $throwable,
                $file->getFilePath(),
                'fichier audio',
            );
        } finally {
            $this->cleanupTempFile($tempFile ?? null);
        }
    }

    /**
     * Send a document to Telegram chat.
     */
    private function sendDocument(int $telegramChatId, File $file, ?string $caption = null): void
    {
        try {
            $this->sendChatAction($telegramChatId, TelegramAction::DOCUMENT);
            $tempFile = $this->prepareTempFile($file->getFilePath(), 'document');
            if ($tempFile === null) {
                return;
            }

            $formattedCaption = $this->formatCaption($caption);
            $inputFile = new InputFile($tempFile, $file->getFilename());

            if ($this->shouldSendWithCaption($formattedCaption)) {
                $result = $this->telegramBotApi->sendDocument(
                    document: $inputFile,
                    chatId: $telegramChatId,
                    caption: $formattedCaption,
                    parseMode: ParseMode::MARKDOWN_V2
                );
                $formattedCaption = null;
            } else {
                $result = $this->telegramBotApi->sendDocument(
                    document: $inputFile,
                    chatId: $telegramChatId
                );
            }

            $this->handleFileSendResult($result, $telegramChatId, $file->getFilePath(), $formattedCaption, 'document');
        } catch (\Throwable $throwable) {
            $this->handleFileSendError($throwable, $file->getFilePath(), 'document');
        } finally {
            $this->cleanupTempFile($tempFile ?? null);
        }
    }

    /**
     * Send a photo to Telegram chat.
     */
    private function sendPhoto(int $telegramChatId, File $file, ?string $caption = null): void
    {
        try {
            $this->sendChatAction($telegramChatId, TelegramAction::PHOTO);
            $tempFile = $this->prepareTempFile($file->getFilePath(), 'image');
            if ($tempFile === null) {
                return;
            }

            $formattedCaption = $this->formatCaption($caption);
            $this->sendPhotoWithInputFile($telegramChatId, $tempFile, $file->getFilePath(), $formattedCaption);
        } catch (\Throwable $throwable) {
            $this->handleFileSendError($throwable, $file->getFilePath(), 'image');
        } finally {
            $this->cleanupTempFile($tempFile ?? null);
        }
    }

    private function prepareTempFile(string $filePath, string $type = 'fichier'): string
    {
        if (! $this->filesystem->fileExists($filePath)) {
            $this->logger->error($type . ' file not found', ['path' => $filePath]);
            throw new \RuntimeException('Generated Telegram file content is missing');
        }

        $fileContent = $this->filesystem->read($filePath);
        $tempFile = tempnam(sys_get_temp_dir(), 'telegram_');
        if ($tempFile === false) {
            throw new \RuntimeException('Failed to create temporary file');
        }

        file_put_contents($tempFile, $fileContent);

        return $tempFile;
    }

    private function formatCaption(?string $caption): ?string
    {
        $caption = trim($caption ?? '');
        return $caption === '' ? null : $this->formatForTelegram($caption);
    }

    private function sendPhotoWithInputFile(int $telegramChatId, string $tempFile, string $imagePath, ?string $formattedCaption): void
    {
        $inputFile = new InputFile($tempFile, basename($imagePath));

        if ($this->shouldSendWithCaption($formattedCaption)) {
            $result = $this->telegramBotApi->sendPhoto(
                photo: $inputFile,
                chatId: $telegramChatId,
                caption: $formattedCaption,
                parseMode: ParseMode::MARKDOWN_V2
            );
            $formattedCaption = null;
        } else {
            $result = $this->telegramBotApi->sendPhoto(
                photo: $inputFile,
                chatId: $telegramChatId
            );
        }

        $this->handleFileSendResult($result, $telegramChatId, $imagePath, $formattedCaption, 'image');
    }

    private function shouldSendWithCaption(?string $formattedCaption): bool
    {
        return $formattedCaption !== null && strlen($formattedCaption) <= 1024;
    }

    private function handleFileSendResult(mixed $result, int $telegramChatId, string $filePath, ?string $remainingCaption, string $type = 'fichier'): void
    {
        if ($result instanceof FailResult) {
            $this->logger->error('Failed to send ' . $type, [
                'chatId' => $telegramChatId,
                'path' => $filePath,
                'error' => $result,
                'caption' => $remainingCaption,
            ]);
            throw new \RuntimeException('Telegram rejected generated file delivery');
        }

        if ($remainingCaption !== null && ! $this->deliveryCheckpoint instanceof \Closure) {
            $this->sendMessage($telegramChatId, $remainingCaption);
        }
    }

    private function handleFileSendError(\Throwable $throwable, string $filePath, string $type = 'fichier'): void
    {
        $message = $throwable instanceof FilesystemException
            ? sprintf('Filesystem error sending %s: ', $type) . $throwable->getMessage()
            : sprintf('Error sending %s: ', $type) . $throwable->getMessage();

        $this->logger->error($message, ['path' => $filePath]);
        throw $throwable;
    }

    private function cleanupTempFile(?string $tempFile): void
    {
        if ($tempFile !== null && file_exists($tempFile)) {
            unlink($tempFile);
        }
    }

    private function cmdHelp(int $telegramChatId): void
    {
        $message = "Commandes disponibles :\n";
        foreach (self::COMMANDS as $key => $val) {
            $message .= sprintf('/%s - %s', $key, $val) . "\n";
        }

        if ($this->settings->get('llm.stop.enabled', false) === true) {
            $message .= "/stop - Arrêter la génération en cours\n";
        }

        $this->sendMessage($telegramChatId, $message);
    }

    /** @param array<int, string> $args */
    private function cmdBrain(int $telegramChatId, array $args): void
    {
        if ($args === []) {
            $this->sendBrainListMessage($telegramChatId);
            return;
        }

        $this->setBrainFromCommand($telegramChatId, $args[0]);
    }

    private function sendBrainListMessage(int $telegramChatId): void
    {
        $message = '**Personnalité actuelle : ';
        $brains = $this->brainRegistry->list();
        $names = array_column($brains, 'name', 'slug');
        $message .= $names[$this->currentBrain()] ?? 'Indisponible. Choisissez une personnalité avec /brain.';

        $message .= "**\n\n---\n_Personnalités disponibles_ :\n";
        if (isset($names[$this->settings->get('session.defaultParams.brain_avatar')])) {
            $message .= "- **reset** : Personnalité par défaut\n";
        }
        foreach ($brains as $brain) {
            $mode = $brain['type'] === 'rag' ? 'Assistant documentaire' : 'Assistant polyvalent';
            $description = $brain['description'] ?: $brain['name'];
            $message .= sprintf('- `%s` : %s (%s)', $brain['slug'], $description, $mode) . "\n";
        }

        $this->sendMessage($telegramChatId, $message);
    }

    private function setBrainFromCommand(int $telegramChatId, string $brain): void
    {
        $success = $this->updateUserSetting('brain_avatar', $brain);

        if ($success) {
            $resolvedBrain = $brain === 'reset'
                ? $this->settings->get('session.defaultParams.brain_avatar')
                : $brain;
            $meta = $this->brainRegistry->getMeta($resolvedBrain);
            $this->sendMessage($telegramChatId, sprintf('Personnalité changée : %s', $meta['name']));
        } else {
            $this->sendMessage($telegramChatId, 'Erreur : personnalité invalide.');
        }
    }

    /** @param array<int, string> $args */
    private function cmdComfyui(int $telegramChatId, array $args): void
    {
        if (! $this->isComfyUIEnabled()) {
            $this->sendMessage($telegramChatId, 'ComfyUI est désactivé.');
            return;
        }

        $workflows = $this->comfyUIWorkflowRegistry->list();
        if ($workflows === []) {
            $this->sendMessage($telegramChatId, 'Aucun workflow ComfyUI disponible.');
            return;
        }

        if ($args === []) {
            $this->sendWorkflowListMessage($telegramChatId, $workflows);
            return;
        }

        $this->setWorkflowFromCommand($telegramChatId, strtolower(trim($args[0])));
    }

    private function isComfyUIEnabled(): bool
    {
        return $this->settings->get('tools.comfyui.enabled') === true;
    }

    /**
     * @param array<int, array{slug:string, label:string}> $workflows
     */
    private function sendWorkflowListMessage(int $telegramChatId, array $workflows): void
    {
        $currentWorkflow = $this->currentWorkflow();
        $message = '**Workflow ComfyUI actuel : ';
        $message .= array_column($workflows, 'label', 'slug')[$currentWorkflow]
            ?? 'Indisponible. Choisissez un workflow avec /comfyui.';

        $message .= "**\n\n---\n_Workflows disponibles_ :\n";
        foreach ($workflows as $workflow) {
            $message .= sprintf('- `%s` : %s', $workflow['slug'], $workflow['label']) . "\n";
        }

        $this->sendMessage($telegramChatId, $message);
    }

    private function setWorkflowFromCommand(int $telegramChatId, string $workflow): void
    {
        if (! $this->comfyUIWorkflowRegistry->has($workflow)) {
            $this->sendMessage($telegramChatId, 'Workflow ComfyUI inconnu.');
            return;
        }

        $success = $this->updateUserSetting('comfyui_workflow', $workflow);

        if ($success) {
            $meta = $this->comfyUIWorkflowRegistry->getMeta($workflow);
            $this->sendMessage($telegramChatId, sprintf('Workflow ComfyUI changé : %s', $meta['label']));
        } else {
            $this->sendMessage($telegramChatId, 'Erreur : impossible de changer le workflow.');
        }
    }
}
