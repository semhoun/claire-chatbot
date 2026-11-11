<?php

declare(strict_types=1);

namespace Test\Unit\Brain;

use App\Brain\LongTermMemory;
use App\Services\Auth;
use App\Services\Session\InMemorySession;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

final class LongTermMemoryTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE long_term_memory (user_id TEXT PRIMARY KEY, content TEXT, updated_at DATETIME)'
        );
    }

    public function testRecallReturnsNothingWhenDisabled(): void
    {
        $session = new InMemorySession([Auth::USERID => 'user-1', LongTermMemory::SESSION_KEY => false]);
        $this->assertSame('', new LongTermMemory($this->connection, $session)->recall());
    }

    public function testMemoryEvolvesAndRemainsIsolatedByUser(): void
    {
        $session = new InMemorySession([Auth::USERID => 'user-1', LongTermMemory::SESSION_KEY => true]);
        $memory = new LongTermMemory($this->connection, $session);
        $memory->store('Le client préfère des réponses courtes.');
        $memory->store('Le client préfère désormais des réponses détaillées.');

        $this->assertSame('Le client préfère désormais des réponses détaillées.', $memory->recall());
        $otherSession = new InMemorySession([Auth::USERID => 'other', LongTermMemory::SESSION_KEY => true]);
        $this->assertSame('', new LongTermMemory($this->connection, $otherSession)->recall());
    }

    public function testEvolutionIsDueOnlyAtConfiguredUserMessageInterval(): void
    {
        $session = new InMemorySession([
            Auth::USERID => 'user-1',
            LongTermMemory::SESSION_KEY => true,
        ]);
        $memory = new LongTermMemory(
            connection: $this->connection,
            session: $session,
            updateEveryUserMessages: 3,
        );

        $this->assertFalse($memory->shouldEvolve(1));
        $this->assertFalse($memory->shouldEvolve(2));
        $this->assertTrue($memory->shouldEvolve(3));
        $this->assertFalse($memory->shouldEvolve(4));
        $this->assertTrue($memory->shouldEvolve(6));
    }

    public function testReplaceOverwritesExistingMemory(): void
    {
        $session = new InMemorySession([
            Auth::USERID => 'user-1',
            LongTermMemory::SESSION_KEY => true,
        ]);
        $memory = new LongTermMemory($this->connection, $session);
        $memory->store('Ancienne mémoire');

        $memory->replace('Mémoire reconstruite');

        $this->assertSame('Mémoire reconstruite', $memory->recall());
    }

    public function testOptimisticWritesRejectStaleAndConcurrentInitialMemories(): void
    {
        foreach (['', 'Original'] as $initial) {
            $this->connection->executeStatement('DELETE FROM long_term_memory');
            $session = new InMemorySession([
                Auth::USERID => 'user-1', LongTermMemory::SESSION_KEY => true,
            ]);
            $memory = new LongTermMemory($this->connection, $session);
            $memory->store($initial);
            $snapshot = $memory->recall();
            $memory->store('Concurrent update', $snapshot);

            try {
                $memory->store('Stale update', $snapshot);
                self::fail('A stale memory update was accepted');
            } catch (\RuntimeException $exception) {
                self::assertSame('Long-term memory changed; refusing stale update', $exception->getMessage());
            }
            self::assertSame('Concurrent update', $memory->recall());
        }
    }

    public function testOptimisticWritesCompareContentsCaseSensitivelyAndAcceptNoOp(): void
    {
        $session = new InMemorySession([
            Auth::USERID => 'user-1', LongTermMemory::SESSION_KEY => true,
        ]);
        $memory = new LongTermMemory($this->connection, $session);
        $memory->store('Original');
        $memory->store('Original', 'Original');
        try {
            $memory->store('Replacement', 'original');
            self::fail('Case-insensitive comparison accepted a stale snapshot');
        } catch (\RuntimeException) {
            self::assertSame('Original', $memory->recall());
        }
    }

    public function testRebuildReplacementCannotOverwriteOrDeleteConcurrentMemory(): void
    {
        foreach (['Replacement', ''] as $content) {
            $session = new InMemorySession([
                Auth::USERID => 'user-1', LongTermMemory::SESSION_KEY => true,
            ]);
            $memory = new LongTermMemory($this->connection, $session);
            $memory->store('Original');
            $snapshot = $memory->recall();
            $memory->store('Concurrent update');

            try {
                $memory->replace($content, $snapshot);
                self::fail('Rebuild replaced a concurrent update');
            } catch (\RuntimeException) {
                self::assertSame('Concurrent update', $memory->recall());
            }
        }
        $memory->replace('', 'Concurrent update');
        self::assertSame('', $memory->recall());
    }

    public function testRawSnapshotRemainsUsableAfterReducingPromptMemoryLimit(): void
    {
        $session = new InMemorySession([
            Auth::USERID => 'user-1', LongTermMemory::SESSION_KEY => true,
        ]);
        new LongTermMemory($this->connection, $session, 10)->store('abcdefghij');
        $memory = new LongTermMemory($this->connection, $session, 5);
        self::assertSame('abcde', $memory->recall());
        self::assertSame('abcdefghij', $memory->snapshot());

        $memory->store('updated', $memory->snapshot());

        self::assertSame('updat', $memory->recall());
        $memory->replace('', $memory->snapshot());
        self::assertSame('', $memory->recall());
    }

    public function testRebuildSnapshotsMemoryBeforeReadingConversationSummaries(): void
    {
        $session = new InMemorySession([
            Auth::USERID => 'user-1', LongTermMemory::SESSION_KEY => true,
        ]);
        $current = 'Original';
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new \Doctrine\DBAL\Platforms\SQLitePlatform());
        $connection->method('fetchOne')->willReturnCallback(static function () use (&$current): string {
            return $current;
        });
        $connection->method('fetchFirstColumn')->willReturnCallback(static function () use (&$current): array {
            $current = 'Concurrent memory';
            return [];
        });
        $connection->expects(self::once())->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params) use (&$current): int {
                self::assertStringStartsWith('DELETE FROM long_term_memory', $sql);
                if ($params['expected'] === $current) {
                    $current = '';
                    return 1;
                }
                return 0;
            }
        );
        $settings = new \App\Services\Settings([
            'llm' => ['longTermMemory' => ['maxCharacters' => 4000, 'rebuildBatchSize' => 20]],
        ]);

        try {
            new \App\Brain\LongTermMemoryRebuilder($connection, $settings, $session)->rebuild();
            self::fail('Rebuild accepted summaries read before a newer memory update');
        } catch (\RuntimeException $exception) {
            self::assertSame('Long-term memory changed; refusing stale replacement', $exception->getMessage());
        }
        self::assertSame('Concurrent memory', $current);
    }
}
