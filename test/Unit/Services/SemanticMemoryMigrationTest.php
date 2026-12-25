<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

require_once __DIR__ . '/../../Support/StorageMigrationFixtures.php';

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Migrations\Version20260930000200;
use App\Test\Support\BackfillSources;
use App\Test\Support\VerifySources;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SemanticMemoryMigrationTest extends TestCase
{
    private Connection $sql;

    protected function setUp(): void
    {
        $this->sql = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->sql->executeStatement('PRAGMA foreign_keys = ON');
        $this->migrate(Version20260930000200::class);
        foreach (['captured' => [], 'indexed' => ['z', '001', 'z'], 'invalid' => []] as $status => $ids) {
            $this->sql->insert('semantic_memory_excerpt', [
                'id' => $status, 'user_id' => 'owner', 'turn_id' => $status, 'thread_id' => 'thread',
                'consent_revision' => 1, 'index_version' => 1, 'status' => $status,
                'content' => $ids === [] ? '' : 'text', 'source_ids' => json_encode($ids, JSON_THROW_ON_ERROR),
                'created_at' => 1, 'updated_at' => 2,
            ]);
        }
    }

    public function testOrderedBackfillAndRollbackPreserveLists(): void
    {
        $query = 'SELECT id, source_ids, status, content FROM semantic_memory_excerpt ORDER BY id';
        $before = $this->sql->fetchAllAssociative($query);
        $this->migrate(BackfillSources::class);
        self::assertSame($before, $this->sql->fetchAllAssociative($query));
        $this->migrate(VerifySources::class);
        self::assertArrayNotHasKey('source_ids', $this->sql->fetchAssociative('SELECT * FROM semantic_memory_excerpt'));
        self::assertSame(['z', '001', 'z'], $this->sql->fetchFirstColumn(
            'SELECT message_id FROM semantic_memory_excerpt_source ORDER BY source_position',
        ));
        $this->migrate(VerifySources::class, 'down');
        $this->migrate(BackfillSources::class, 'down');
        self::assertSame($before, $this->sql->fetchAllAssociative($query));
    }

    public static function invalidLists(): iterable
    {
        foreach (['{', '{"0":"x"}', 'null', '[1]', '[""]', '["' . str_repeat('x', 256) . '"]'] as $json) {
            yield [$json];
        }
    }

    #[DataProvider('invalidLists')]
    public function testInvalidLegacyDataAborts(string $json): void
    {
        $this->sql->update('semantic_memory_excerpt', ['source_ids' => $json], ['id' => 'indexed']);
        $this->expectException(AbortMigration::class);
        $this->migrate(BackfillSources::class);
    }

    public function testVerificationRefusesChangedMessageBeforeDrop(): void
    {
        $this->migrate(BackfillSources::class);
        $this->sql->update('semantic_memory_excerpt_source', ['message_id' => 'Z'], ['source_position' => 0]);
        try {
            $this->migrate(VerifySources::class);
            self::fail('Verification accepted a case change');
        } catch (AbortMigration) {
            self::assertSame('["z","001","z"]', $this->sql->fetchOne(
                "SELECT source_ids FROM semantic_memory_excerpt WHERE id = 'indexed'",
            ));
        }
    }

    private function migrate(string $class, string $direction = 'up'): void
    {
        $migration = new $class($this->sql, new NullLogger());
        $migration->$direction(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->sql->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }
}
