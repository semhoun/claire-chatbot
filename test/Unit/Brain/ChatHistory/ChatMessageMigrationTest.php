<?php

declare(strict_types=1);

namespace App\Test\Unit\Brain\ChatHistory;

require_once __DIR__ . '/../../../Support/StorageMigrationFixtures.php';

use App\Brain\ChatHistory\UserChatHistory;
use App\Services\Auth;
use App\Services\Session\InMemorySession;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use App\Test\Support\BackfillMessages;
use App\Test\Support\VerifyMessages;
use NeuronAI\Chat\Messages\AssistantMessage;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ChatMessageMigrationTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('PRAGMA foreign_keys = ON');
        $this->db->executeStatement('CREATE TABLE chat_history (id INTEGER PRIMARY KEY, user_id TEXT, thread_id TEXT,
            revision INTEGER DEFAULT 6, current_turn_id TEXT, title TEXT, summary TEXT, updated_at TEXT,
            display_messages_count INTEGER, messages TEXT, display_messages TEXT, stored_messages TEXT)');
        $message = ['__id' => 'same', 'role' => 'user', '__meta' => ['tool_options' => new \stdClass()]];
        $this->db->insert('chat_history', [
            'user_id' => 'owner', 'thread_id' => 'thread', 'display_messages_count' => 1,
            'messages' => json_encode([$message + ['content' => 'active']], JSON_THROW_ON_ERROR),
            'display_messages' => json_encode([$message + ['content' => 'visible']], JSON_THROW_ON_ERROR),
            'stored_messages' => json_encode([['message' => $message + ['content' => 'stored'],
                'archived' => false]], JSON_THROW_ON_ERROR),
        ]);
        $legacy = ['role' => 'user', 'content' => 'repeat'];
        $this->db->insert('chat_history', [
            'user_id' => 'owner', 'thread_id' => 'legacy', 'display_messages_count' => 2,
            'messages' => json_encode([$legacy], JSON_THROW_ON_ERROR),
            'display_messages' => json_encode([$legacy, $legacy], JSON_THROW_ON_ERROR),
        ]);
        $this->migrate(BackfillMessages::class);
    }

    private function migrate(string $class, string $direction = 'up'): void
    {
        $migration = new $class($this->db, new NullLogger());
        $migration->$direction(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    private function history(string $thread = 'thread'): UserChatHistory
    {
        return new UserChatHistory(new InMemorySession([Auth::USERID => 'owner']),
            $this->db->getNativeConnection(), threadId: $thread);
    }

    public function testVerificationBlocksDestructiveStepOnChangedPayload(): void
    {
        $this->db->executeStatement("UPDATE chat_message SET payload = '{}' WHERE history_id = 1");
        $this->expectException(AbortMigration::class);
        $this->migrate(VerifyMessages::class);
    }

    public function testIndependentProjectionsAndLegacyOccurrencesSurviveCutover(): void
    {
        $this->migrate(VerifyMessages::class);
        self::assertArrayNotHasKey('messages', $this->db->fetchAssociative('SELECT * FROM chat_history'));
        $legacy = $this->history('legacy');
        [$first, $second] = $legacy->getDisplayMessages();
        self::assertNotSame($first->getId(), $second->getId());
        self::assertSame($second->getId(), $legacy->getMessages()[0]->getId());
        self::assertCount(2, $legacy->getStoredMessages());
        $this->db->executeStatement('DELETE FROM chat_history WHERE id = 2');
        self::assertSame(3, $this->db->fetchOne('SELECT COUNT(*) FROM chat_message'));
        self::assertStringContainsString('"tool_options":{}', $this->db->fetchOne('SELECT payload FROM chat_message'));
        foreach (['UPDATE', 'DELETE'] as $action) {
            $this->db->executeStatement("CREATE TRIGGER reject_$action BEFORE $action ON chat_message
                BEGIN SELECT RAISE(ABORT, 'unexpected rewrite'); END");
        }
        $writer = $this->history();
        $stale = $this->history();
        $answer = new AssistantMessage('answer');
        $writer->addMessage($answer)->addMessage($answer);
        self::assertSame(6, $this->db->fetchOne('SELECT COUNT(*) FROM chat_message'));
        self::assertSame(7, $this->db->fetchOne('SELECT revision FROM chat_history'));
        $fresh = $this->history();
        self::assertSame('active', $fresh->getMessages()[0]->getContent());
        self::assertSame('visible', $fresh->getDisplayMessages()[0]->getContent());
        self::assertSame('stored', $fresh->getStoredMessages()[0]->getContent());
        $this->expectExceptionMessage('refusing stale snapshot');
        $stale->addMessage(new AssistantMessage('late'));
    }

    public function testChildFailureRollsBackRevisionAndEarlierInsertsInsideOuterTransaction(): void
    {
        $this->migrate(VerifyMessages::class);
        $this->db->executeStatement("CREATE TRIGGER reject_stored BEFORE INSERT ON chat_message
            WHEN NEW.projection = 'stored' BEGIN SELECT RAISE(ABORT, 'archive failure'); END");
        $this->db->beginTransaction();
        try {
            $this->history()->addMessage(new AssistantMessage('failed'));
            self::fail('Expected failing archive insert');
        } catch (\PDOException $error) {
            self::assertStringContainsString('archive failure', $error->getMessage());
        }
        self::assertTrue($this->db->getNativeConnection()->inTransaction());
        $this->db->commit();
        self::assertSame(6, $this->db->fetchOne('SELECT revision FROM chat_history WHERE id = 1'));
        self::assertSame(3, $this->db->fetchOne('SELECT COUNT(*) FROM chat_message WHERE history_id = 1'));
        $this->migrate(VerifyMessages::class, 'down');
        $this->migrate(BackfillMessages::class, 'down');
        self::assertStringContainsString('visible', $this->db->fetchOne('SELECT display_messages FROM chat_history'));
    }
}
