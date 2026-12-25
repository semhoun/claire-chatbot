<?php

declare(strict_types=1);

namespace App\Brain\ChatHistory;

use App\Services\Auth;
use App\Services\Observability\SqlInstrumentation;
use App\Services\Session\SessionInterface;
use App\Services\Settings;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\MessageDeserializer;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use PDO;

/**
 * Based on NeuronAI\Chat\History\SQLChatHistory.
 */
class UserChatHistory
{
    public const string TABLE = 'chat_history';

    public const string CHAT_WEB = 'web';

    public const string CHAT_TELEGRAM = 'telegram';

    public const string MESSAGE_ID_METADATA = 'claire_message_id';

    public const string MESSAGE_ID_PATTERN = '/\A[A-Za-z][A-Za-z0-9_.:-]{0,127}\z/';

    public const string AUDIO_REQUEST_ID_METADATA = 'claire_audio_request_id';

    public const string AUDIO_REQUEST_ID_PATTERN = '/\A[A-Za-z0-9._-]{1,128}\z/';

    /** @var list<Message> */
    protected array $history = [];

    protected ?string $title = null;

    protected ?string $summary = null;

    /**
     * @var array<Message>
     */
    protected array $displayHistory = [];

    /** @var array<string, array{message: Message, archived: bool}> */
    private array $stored = [];

    private ?int $historyId = null;

    private array $loadedRows = ChatMessageRows::BLANK;
    private readonly mixed $ownerId;

    private bool $loaded = false;

    private ?UserMessageStore $userMessageStore = null;

    private ?SqlInstrumentation $sqlInstrumentation = null;

    private ?string $loadedVersion = null;

    private ?int $loadedRevision = null;

    private ?string $loadedTurnId = null;

    public function __construct(
        protected SessionInterface $session,
        protected PDO $pdo,
        protected int $contextWindow = 50000,
        protected ?string $threadId = null,
        private readonly bool $createIfMissing = true,
    ) {
        $this->ownerId = $session->get(Auth::USERID);
        if ($this->threadId !== null) {
            $this->load();
        }
    }

    public function messageStore(): UserMessageStore
    {
        return $this->userMessageStore ??= new UserMessageStore($this);
    }

    public function getThreadId(): ?string
    {
        return $this->threadId;
    }

    public function assertOwner(): void
    {
        if ($this->ownerId === null || $this->ownerId === ''
            || $this->session->get(Auth::USERID) !== $this->ownerId) {
            throw new \RuntimeException('Chat history owner mismatch');
        }
    }

    /** @return list<Message> */
    public function getMessages(): array
    {
        $this->assertOwner();
        return $this->history;
    }

    public function getLastMessage(): Message|false
    {
        $this->assertOwner();
        return end($this->history);
    }

    public function addMessage(Message $message): self
    {
        $this->assertOwner();
        if (isset($this->stored[$message->getId()])) {
            return $this;
        }

        $append = count($this->loadedRows['active']) === count($this->history)
            && count($this->loadedRows['display']) === count($this->displayHistory)
            && count($this->loadedRows['stored']) === count($this->stored);
        $this->history[] = clone $message;
        $this->onNewMessage(clone $message);
        $this->stored[$message->getId()] = ['message' => clone $message, 'archived' => false];
        if ($this->threadId === null) {
            return $this;
        }
        if (!$append) {
            // Legacy opening repair or filtered internal messages also need persisting.
            $this->persistHistories();
            return $this;
        }
        $rows = $this->loadedRows;
        $row = ChatMessageRows::row($message->jsonSerialize());
        $rows['active'][] = $row;
        $rows['stored'][] = $row;
        if (count($this->displayHistory) > count($rows['display'])) {
            $rows['display'][] = $row;
        }
        $this->writeRows($rows, false);
        return $this;
    }

    /** @return list<Message> */
    public function getStoredMessages(?int $limit = null, ?string $before = null): array
    {
        $this->assertOwner();
        if ($limit !== null && $limit < 1) {
            throw new \InvalidArgumentException('Invalid history page limit');
        }

        $messages = array_column(array_values($this->stored), 'message');
        if ($before !== null) {
            $index = array_search($before, array_keys($this->stored), true);
            $messages = $index === false ? [] : array_slice($messages, 0, $index);
        }

        return $limit === null ? $messages : array_slice($messages, -$limit);
    }

    public function archiveMessages(int $count): void
    {
        if ($count < 0) {
            throw new \InvalidArgumentException('Invalid archive count');
        }

        if ($count > 0) {
            $this->history = array_slice($this->history, $count);
            $this->persistHistories();
        }
    }

    /** Explicit post-processing, never an append with an existing ID. */
    public function updateMessage(Message $message): void
    {
        $this->assertOwner();
        if (! isset($this->stored[$message->getId()])) {
            throw new \RuntimeException('Cannot update an unknown history message');
        }

        foreach ($this->history as &$active) {
            if ($active->getId() === $message->getId()) {
                $active = clone $message;
            }
        }

        unset($active);
        $canonical = clone $message;
        foreach ($this->displayHistory as &$visible) {
            if ($visible->getId() === $message->getId()) {
                $metadata = $visible->jsonSerialize()['__meta'];
                $visible = clone $message;
                foreach ([self::MESSAGE_ID_METADATA, self::AUDIO_REQUEST_ID_METADATA] as $key) {
                    if (array_key_exists($key, $metadata)) {
                        $visible->addMetadata($key, $metadata[$key]);
                    }
                }
                $canonical = clone $visible;
            }
        }

        unset($visible);
        $this->stored[$message->getId()]['message'] = $canonical;
        $this->persistHistories();
    }

    /**
     * Call on a fresh facade inside complete()'s atomic callback, after the stopped CAS.
     * The helper's entire current turn replaces its possibly already-written prefix by ID.
     *
     * @param list<Message> $messages
     */
    public function persistStoppedTurn(array $messages, string $assistantClaireId, string $turnId): void
    {
        $this->assertOwner();
        if (! $this->pdo->inTransaction() || $this->threadId === null) {
            throw new \RuntimeException('Stopped history requires the terminal transaction');
        }

        if (preg_match(self::MESSAGE_ID_PATTERN, $assistantClaireId) !== 1) {
            throw new \InvalidArgumentException('Invalid stopped assistant identity');
        }

        $statement = $this->pdo->prepare('SELECT id, user_id, thread_id, status FROM chat_turn'
            . ' WHERE user_id = ? AND thread_id = ? ORDER BY history_revision DESC LIMIT 1');
        $this->executeStatement($statement, [$this->ownerId, $this->threadId]);

        $turn = $statement->fetch(PDO::FETCH_ASSOC);
        if ($turn === false || $turn['id'] !== $turnId || $turn['user_id'] !== (string) $this->ownerId
            || $turn['thread_id'] !== $this->threadId || $turn['status'] !== 'stopped') {
            throw new \RuntimeException('Stopped history terminal identity mismatch');
        }

        $this->refresh(); // Never bypass a stale facade's revision/snapshot/xmin guard.
        if ($this->loadedTurnId !== null || $messages === []
            || ! $messages[0] instanceof UserMessage || $messages[0] instanceof ToolResultMessage) {
            throw new \RuntimeException('Stopped history requires accepted user input');
        }

        $messages = array_map(static fn (Message $message): Message => clone $message, $messages);
        $ids = array_map(static fn (Message $message): string => $message->getId(), $messages);
        if (count(array_unique($ids)) !== count($ids)) {
            throw new \InvalidArgumentException('Duplicate stopped message identity');
        }

        $last = array_last($messages);
        if ($last instanceof ToolCallMessage) {
            throw new \InvalidArgumentException('Stopped history contains unanswered tool calls');
        }

        new \App\Services\GenerationStopHistoryTrimmer()->trim($messages, PHP_INT_MAX);
        foreach ($messages as $index => $message) {
            if ($message instanceof ToolResultMessage) {
                $calls = $messages[$index - 1]->getToolCalls();
                $results = $message->getToolCalls();
                if (array_map(static fn ($call) => $call->getCallId(), $calls)
                    !== array_map(static fn (\NeuronAI\Tools\ToolCall $toolCall): ?string => $toolCall->getCallId(), $results)
                    || array_any($results, static fn (\NeuronAI\Tools\ToolCall $toolCall): bool => ! $toolCall->hasResult())) {
                    throw new \InvalidArgumentException('Stopped history contains incomplete tool results');
                }
            }

            $meta = $message->jsonSerialize()['__meta'];
            if (! array_key_exists('timestamp', $meta)) {
                $meta['timestamp'] = ($this->stored[$message->getId()]['message'] ?? null)
                    ?->getMetadata('timestamp') ?? gmdate(DATE_ATOM);
            }

            unset($meta[self::AUDIO_REQUEST_ID_METADATA], $meta[self::MESSAGE_ID_METADATA]);
            $message->setMetadata($meta);
        }

        $last->addMetadata('generation_stopped', true);
        $firstId = $ids[0];
        $cutoff = array_search($firstId, array_keys($this->stored), true);
        $prefix = $cutoff === false ? $this->stored : array_slice($this->stored, 0, $cutoff, true);
        foreach ($ids as $id) {
            if (isset($prefix[$id])) {
                throw new \RuntimeException('Stopped message belongs to an earlier turn');
            }
        }

        $keep = static fn (Message $message): bool => isset($prefix[$message->getId()]);
        $this->history = [...array_filter($this->history, $keep), ...$messages];
        $this->displayHistory = array_values(array_filter($this->displayHistory, $keep));
        $this->stored = $prefix;
        foreach ($messages as $message) {
            $visible = clone $message;
            if ($message === $last && ($message instanceof AssistantMessage || $message instanceof ToolResultMessage)) {
                $visible->addMetadata(self::MESSAGE_ID_METADATA, $assistantClaireId);
            }

            $this->onNewMessage($visible);
        }

        $this->persistHistories();
    }

    public function flushAll(): self
    {
        $this->clear();
        return $this;
    }

    public function setThreadId(string $threadId): void
    {
        $this->assertOwner();
        if ($this->threadId === $threadId) {
            return;
        }

        $this->threadId = $threadId;
        $this->userMessageStore = null;
        $this->loadedRevision = null;
        $this->loadedTurnId = null;
        $this->loaded = false;
        $this->load();
    }

    /** @param array<Message> $messages */
    public function replaceMessages(array $messages): void
    {
        $this->setMessages($messages);
    }

    /**
     * @param array<Message> $messages
     */
    public function replaceDisplayMessages(array $messages): void
    {
        $this->setDisplayMessages($messages);
    }

    public function initializeWithOpeningMessage(AssistantMessage $assistantMessage, bool $display = true): void
    {
        $this->history = [$this->openingContextMessage(), $assistantMessage];
        $this->displayHistory = $display ? [$assistantMessage] : [];
        $this->persistHistories();
    }

    /** @return array<Message> */
    public function getDisplayMessages(): array
    {
        $this->assertOwner();
        return $this->displayHistory;
    }

    /** Persist the Web/audio identity on the final display message, without changing LLM context. */
    public function identifyLastAssistantMessage(string $messageId, ?string $audioRequestId = null): void
    {
        if (preg_match(self::MESSAGE_ID_PATTERN, $messageId) !== 1) {
            throw new \InvalidArgumentException('Invalid assistant message ID');
        }

        if ($audioRequestId !== null && preg_match(self::AUDIO_REQUEST_ID_PATTERN, $audioRequestId) !== 1) {
            throw new \InvalidArgumentException('Invalid audio request ID');
        }

        $index = array_key_last($this->displayHistory);
        $message = $index === null ? null : $this->displayHistory[$index];
        if (! $message instanceof AssistantMessage || $message instanceof ToolCallMessage) {
            throw new \RuntimeException('Final assistant message is missing from display history');
        }

        $this->displayHistory[$index] = (clone $message)
            ->addMetadata(self::MESSAGE_ID_METADATA, $messageId)
            ->addMetadata(self::AUDIO_REQUEST_ID_METADATA, $audioRequestId);
        $this->stored[$message->getId()]['message'] = clone $this->displayHistory[$index];
        $this->persistHistories();
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function getSummary(): ?string
    {
        return $this->summary;
    }

    public function removeLastExchange(): ?string
    {
        $this->assertOwner();
        $before = [...$this->history, ...$this->displayHistory];
        $lastUserMessage = $this->removeLastExchangeFromMessages($this->history);
        $lastVisibleUser = $this->removeLastExchangeFromMessages($this->displayHistory);
        $lastUserMessage = $lastVisibleUser ?? $lastUserMessage;
        if (! $lastUserMessage instanceof UserMessage) {
            return null;
        }

        $cutoff = array_search($lastUserMessage->getId(), array_keys($this->stored), true);
        if ($cutoff !== false) {
            $this->stored = array_slice($this->stored, 0, $cutoff, true);
        }

        $remaining = array_flip(array_map(
            static fn (Message $message): string => $message->getId(),
            [...$this->history, ...$this->displayHistory]
        ));
        foreach ($before as $message) {
            if (! isset($remaining[$message->getId()])) {
                unset($this->stored[$message->getId()]);
            }
        }

        $this->persistHistories();

        return $lastUserMessage->getContent();
    }

    /** @return array<int, array<string, mixed>> */
    public function getFormattedMessages(): array
    {
        $this->assertOwner();
        if ($this->displayHistory === []) {
            return [];
        }

        return new MessageFormatter($this->displayHistory)->format();
    }

    public function refresh(): void
    {
        $this->load();
    }

    public function validateMessageSequences(): void
    {
        $llmMessages = $this->fixMessageSequence($this->history);

        if (count($llmMessages) === count($this->history)) {
            return;
        }

        $this->history = $llmMessages;
        $this->persistHistories();
    }

    protected function load(): void
    {
        $this->assertOwner();
        $versionColumn = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
            ? ', xmin::text AS version' : '';
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, thread_id, title, summary, revision, current_turn_id' . $versionColumn
            . ' FROM chat_history WHERE user_id = :user_id AND thread_id = :thread_id'
        );
        $this->executeStatement($stmt, [
            'user_id' => $this->session->get(Auth::USERID),
            'thread_id' => $this->threadId,
        ]);

        $history = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($history === []) {
            if ($this->loadedRevision !== null) {
                throw new \RuntimeException('Chat history changed or was deleted; refusing stale snapshot');
            }

            $this->history = [];
            $this->displayHistory = [];
            $this->title = null;
            $this->summary = null;
            $this->stored = [];
            $this->loadedRows = ChatMessageRows::BLANK;
            $this->historyId = null;
            $this->loadedVersion = null;
            $this->loaded = true;
            return;
        }

        $history = $history[0];
        if ($this->loaded && $this->loadedRevision === null) {
            throw new \RuntimeException('Chat history changed or was deleted; refusing stale snapshot');
        }

        $this->loaded = true;
        if ((string) $history['user_id'] !== (string) $this->ownerId || $history['thread_id'] !== $this->threadId) {
            throw new \RuntimeException('Chat history owner or thread mismatch');
        }

        $id = (int) $history['id'];
        $rows = new ChatMessageRows($this->pdo)->read($id);
        if ($this->loadedRevision !== null
            && ($this->loadedRevision !== (int) $history['revision']
                || $this->loadedTurnId !== $history['current_turn_id']
                || $this->historyId !== $id || $this->loadedRows !== $rows
                || $this->loadedVersion !== ($history['version'] ?? null))) {
            throw new \RuntimeException('Chat history changed or was deleted; refusing stale snapshot');
        }

        $this->historyId = $id;
        $this->loadedRows = $rows;
        $this->loadedRevision = (int) $history['revision'];
        $this->loadedTurnId = $history['current_turn_id'];
        $this->loadedVersion = $history['version'] ?? null;
        $this->title = $history['title'];
        $this->summary = $history['summary'];

        $deserialize = static fn (array $row): Message => new MessageDeserializer()
            ->deserialize(json_decode($row[3], true, flags: JSON_THROW_ON_ERROR));
        $this->displayHistory = self::visibleMessages(array_map($deserialize, $rows['display']));
        $this->history = array_map($deserialize, $rows['active']);
        $this->stored = [];
        foreach ($rows['stored'] as $row) {
            $this->stored[$row[0]] = ['message' => $deserialize($row), 'archived' => (bool) $row[2]];
        }
        if (($this->history[0] ?? null) instanceof AssistantMessage) {
            array_unshift($this->history, $this->openingContextMessage());
            $this->synchronizeStored();
        }
    }

    protected function onNewMessage(Message $message): void
    {
        if ($message->getMetadata('message_type') === 'out_of_context') {
            return;
        }

        $this->displayHistory[] = $message;
    }

    /** @param array<Message> $messages */
    protected function setMessages(array $messages): void
    {
        $this->history = $messages;

        if ($this->displayHistory === []) {
            $this->displayHistory = self::visibleMessages($messages);
        }

        $this->persistHistories();
    }

    /**
     * @param array<Message> $messages
     */
    protected function setDisplayMessages(array $messages): void
    {
        $this->displayHistory = $messages;
        foreach (self::visibleMessages($messages) as $message) {
            $this->stored[$message->getId()] = ['message' => clone $message, 'archived' => true];
        }
        $this->persistHistories();
    }

    protected function clear(): void
    {
        $this->stored = [];
        $this->history = [];
        $this->displayHistory = [];
        $this->persistHistories(clearMetadata: true);
        $this->title = null;
        $this->summary = null;
    }

    /**
     * Fix message sequence by removing invalid messages.
     *
     * Ensures proper user/assistant alternation and tool call/tool result pairing.
     * Last message must be an assistant message.
     *
     * @param array<Message> $messages
     *
     * @return array<Message>
     */
    protected function fixMessageSequence(array $messages): array
    {
        if ($messages === []) {
            return [];
        }

        return new MessageSequenceFixer()->fix($messages);
    }

    /**
     * @param array<Message> $messages
     */
    private function removeLastExchangeFromMessages(array &$messages): ?UserMessage
    {
        while ($messages !== []) {
            $message = array_pop($messages);

            if ($message instanceof UserMessage && ! $message instanceof ToolResultMessage) {
                return $message;
            }
        }

        return null;
    }

    private function persistHistories(bool $clearMetadata = false): void
    {
        $this->assertOwner();
        $this->displayHistory = self::visibleMessages($this->displayHistory);
        $this->synchronizeStored();
        if ($this->threadId === null) {
            return;
        }

        $this->writeRows($this->messageRows(), $clearMetadata);
    }

    private function writeRows(array $rows, bool $clearMetadata): void
    {
        $outer = $this->pdo->inTransaction();
        $outer ? $this->pdo->exec('SAVEPOINT history_write') : $this->pdo->beginTransaction();
        try {
            [$id, $version] = $this->advanceRevision($clearMetadata);
            $store = new ChatMessageRows($this->pdo);
            // Detect out-of-band edits byte-for-byte, even under case-insensitive MySQL collations.
            if ($this->historyId !== null && $store->read($id, true) !== $this->loadedRows) {
                throw new \RuntimeException('Chat history changed or was deleted; refusing stale snapshot');
            }
            $store->write($id, $this->loadedRows, $rows);
            $outer ? $this->pdo->exec('RELEASE SAVEPOINT history_write') : $this->pdo->commit();
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                if ($outer) {
                    $this->pdo->exec('ROLLBACK TO SAVEPOINT history_write');
                    $this->pdo->exec('RELEASE SAVEPOINT history_write');
                } else {
                    $this->pdo->rollBack();
                }
            }
            throw $error;
        }
        $this->historyId = $id;
        $this->loadedVersion = $version;
        $this->loadedRevision = ($this->loadedRevision ?? 0) + 1;
        $this->loadedRows = $rows;
    }

    /** @return array{int,?string} */
    private function advanceRevision(bool $clearMetadata): array
    {
        $postgres = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
        $count = count($this->displayHistory);
        if ($this->loadedRevision === null) {
            if (! $this->createIfMissing) {
                throw new \RuntimeException('Chat history missing; refusing stale snapshot');
            }
            $insert = $this->pdo->prepare('INSERT INTO chat_history'
                . ' (user_id, thread_id, display_messages_count, revision) VALUES (?, ?, ?, 1)'
                . ($postgres ? ' RETURNING id, xmin::text' : ''));
            try {
                $this->executeStatement($insert, [$this->ownerId, $this->threadId, $count]);
            } catch (\PDOException $exception) {
                throw new \RuntimeException('Chat history changed or was deleted; refusing stale snapshot', 0, $exception);
            }
            if ($postgres) {
                [$id, $version] = $insert->fetch(PDO::FETCH_NUM);
                return [(int) $id, $version];
            }
            return [(int) $this->pdo->lastInsertId(), null];
        }

        $params = [$count, $this->historyId, $this->threadId, $this->ownerId, $this->loadedRevision];
        $sql = 'UPDATE chat_history SET display_messages_count = ?, revision = revision + 1'
            . ($clearMetadata ? ', title = NULL, summary = NULL' : '')
            . ' WHERE id = ? AND thread_id = ? AND user_id = ? AND revision = ?';
        if ($this->loadedTurnId === null) {
            $sql .= ' AND current_turn_id IS NULL';
        } else {
            $sql .= ' AND current_turn_id = ?';
            $params[] = $this->loadedTurnId;
        }
        if ($postgres) {
            $sql .= ' AND xmin::text = ? RETURNING xmin::text';
            $params[] = $this->loadedVersion;
        }
        $stmt = $this->pdo->prepare($sql);
        $this->executeStatement($stmt, $params);
        if ($stmt->rowCount() !== 1) {
            throw new \RuntimeException('Chat history changed or was deleted; refusing stale snapshot');
        }
        return [$this->historyId, $postgres ? (string) $stmt->fetchColumn() : null];
    }

    /** @param array<int|string, mixed> $parameters */
    private function executeStatement(\PDOStatement $pdoStatement, array $parameters): bool
    {
        try {
            $this->sqlInstrumentation ??= SqlInstrumentation::fromSettings(new Settings([
                'observability' => require Settings::getAppRoot() . '/config/settings/observability.php',
            ]));
            $dbSystem = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $sql = $pdoStatement->queryString;
        } catch (\Throwable) {
            return $pdoStatement->execute($parameters);
        }

        return $this->sqlInstrumentation->measure(
            $sql,
            $dbSystem,
            static fn (): bool => $pdoStatement->execute($parameters),
        );
    }

    private function openingContextMessage(): UserMessage
    {
        $userMessage = new UserMessage(
            <<<'CONTEXT'
Le message assistant suivant est le message d’ouverture déjà envoyé à l’utilisateur.
Prends-le en compte dans la suite de la conversation.
CONTEXT
        );
        $userMessage->addMetadata('message_type', 'out_of_context');
        $userMessage->setId('legacy-opening-' . hash('sha256', $this->ownerId . ':' . $this->threadId));

        return $userMessage;
    }

    /**
     * @param array<Message> $messages
     * @return list<Message>
     */
    private static function visibleMessages(array $messages): array
    {
        return array_values(array_filter(
            $messages,
            static fn (Message $message): bool => $message->getMetadata('message_type') !== 'out_of_context',
        ));
    }

    private function messageRows(): array
    {
        $rows = ChatMessageRows::BLANK;
        foreach (['active' => $this->history, 'display' => $this->displayHistory] as $view => $messages) {
            foreach ($messages as $message) {
                $rows[$view][] = ChatMessageRows::row($message->jsonSerialize());
            }
        }
        foreach ($this->stored as $record) {
            $rows['stored'][] = ChatMessageRows::row($record['message']->jsonSerialize(), $record['archived']);
        }
        return $rows;
    }

    private function synchronizeStored(): void
    {
        // Insert newly recovered internal messages immediately before their next known active neighbour.
        if ($this->stored === []) {
            foreach ($this->displayHistory as $message) {
                $this->stored[$message->getId()] = ['message' => clone $message, 'archived' => true];
            }

            foreach ($this->history as $index => $message) {
                if (isset($this->stored[$message->getId()])) {
                    continue;
                }

                $position = count($this->stored);
                foreach (array_slice($this->history, $index + 1) as $next) {
                    $found = array_search($next->getId(), array_keys($this->stored), true);
                    if ($found !== false) {
                        $position = $found;
                        break;
                    }
                }

                $this->stored = array_slice($this->stored, 0, $position, true)
                    + [$message->getId() => ['message' => clone $message, 'archived' => false]]
                    + array_slice($this->stored, $position, null, true);
            }
        }

        foreach ($this->stored as &$record) {
            $record['archived'] = true;
        }

        unset($record);
        foreach ($this->displayHistory as $message) {
            $this->stored[$message->getId()] ??= ['message' => clone $message, 'archived' => true];
        }

        foreach ($this->history as $message) {
            $id = $message->getId();
            $this->stored[$id] ??= ['message' => clone $message, 'archived' => false];
            $this->stored[$id]['archived'] = false;
        }
    }
}
