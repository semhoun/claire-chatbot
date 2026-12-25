<?php

declare(strict_types=1);

namespace App\Test\Integration;

require_once __DIR__ . '/../Support/StorageMigrationFixtures.php';

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Direction;
use Doctrine\Migrations\Version\Version;
use Migrations\Version20260912130000;
use App\Test\Support\BackfillDeliveries;
use App\Test\Support\VerifyDeliveries;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

use App\Services\TelegramJournal;

/** Real Doctrine execution; each server test creates and removes its own database. */
final class TelegramStorageMigrationTest extends TestCase
{
    private ?Connection $connection = null;
    private ?Connection $admin = null;
    private string $database = '';

    public static function drivers(): array
    {
        return [['pdo_sqlite'], ['pdo_mysql'], ['pdo_pgsql']];
    }

    #[DataProvider('drivers')]
    public function testMigrationsExecuteAndReverseWithLargePayloads(string $driver): void
    {
        $connection = $this->open($driver);
        $transactional = $driver !== 'pdo_mysql';
        $classes = [Version20260912130000::class, BackfillDeliveries::class, VerifyDeliveries::class];
        foreach ($classes as $class) {
            self::assertSame($transactional, (new $class($connection, new NullLogger()))->isTransactional());
        }
        $makeFactory = static fn (): DependencyFactory => DependencyFactory::fromConnection(new ConfigurationArray([
            'migrations' => $classes,
            'all_or_nothing' => $transactional,
            'transactional' => $transactional,
            'table_storage' => ['table_name' => 'db_version_storage_test'],
        ]), new ExistingConnection($connection), new NullLogger());
        $factory = $makeFactory();
        $factory->getMetadataStorage()->ensureInitialized();
        $versions = array_map(static fn (string $class): Version => new Version($class), $classes);
        $config = new MigratorConfiguration();
        $config->setAllOrNothing($transactional);
        $factory->getMigrator()->migrate(
            $factory->getMigrationPlanCalculator()->getPlanForVersions([$versions[0]], Direction::UP), $config,
        );

        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM db_version_storage_test'));
        $schema = $connection->createSchemaManager();
        $journal = $schema->introspectTable('telegram_generation');
        self::assertCount(0, $journal->getForeignKeys());
        foreach (['user_id', 'thread_id', 'bot_id', 'update_id'] as $field) {
            self::assertTrue($journal->getColumn($field)->getNotnull());
        }
        self::assertContains(['delivered', 'compacted', 'completed_at', 'id'], array_map(
            static fn ($index): array => $index->getColumns(), $journal->getIndexes(),
        ));
        self::assertEqualsCanonicalizing(['db_version_storage_test', 'telegram_generation'], $schema->listTableNames());

        $body = str_repeat('reply:', 12_000);
        $steps = ['_voice_plan' => ['voice' => 'voice', 'emotion' => null, 'maxChars' => 80],
            'text:0' => ['status' => 'confirmed'],
            'voice:0' => ['attempts' => 2, 'status' => 'uncertain', 'lastError' => $body]];
        $legacy = $steps + ['_terminal' => ['status' => 'stopped']];
        $connection->insert('telegram_generation', [
            'id' => str_repeat('a', 64), 'user_id' => 'user', 'thread_id' => 'thread',
            'bot_id' => 'bot', 'update_id' => 'update:1', 'attempted' => 1, 'delivered' => 1,
            'compacted' => 0, 'response' => $body, 'deliveries' => json_encode($legacy, JSON_THROW_ON_ERROR),
            'completed_at' => 1700000000, 'created_at' => 1700000000, 'updated_at' => 1700000000, 'revision' => 1,
        ]);
        self::assertSame($body, $connection->fetchOne('SELECT response FROM telegram_generation'));

        $factory = $makeFactory();
        $new = array_slice($versions, 1);
        $factory->getMigrator()->migrate(
            $factory->getMigrationPlanCalculator()->getPlanForVersions($new, Direction::UP), $config,
        );
        self::assertFalse($schema->introspectTable('telegram_generation')->hasColumn('deliveries'));
        $child = $schema->introspectTable('telegram_generation_delivery');
        self::assertCount(1, $child->getForeignKeys());
        self::assertSame(['generation_id', 'step_key'], $child->getPrimaryKey()->getColumns());
        $record = (new TelegramJournal($connection))->load(str_repeat('a', 64));
        self::assertTrue($record['stopped']);
        self::assertSame(1, $record['_revision']);
        self::assertSame($steps, $record['deliveries']);
        $factory = $makeFactory();
        $factory->getMigrator()->migrate(
            $factory->getMigrationPlanCalculator()->getPlanForVersions($new, Direction::DOWN), $config,
        );
        self::assertSame($legacy, json_decode($connection->fetchOne('SELECT deliveries FROM telegram_generation'),
            true, flags: JSON_THROW_ON_ERROR));

        $factory = $makeFactory();
        $factory->getMigrator()->migrate(
            $factory->getMigrationPlanCalculator()->getPlanForVersions([$versions[0]], Direction::DOWN), $config,
        );
        $tables = $connection->createSchemaManager()->listTableNames();
        self::assertNotContains('telegram_generation', $tables);
        self::assertSame(['db_version_storage_test'], $tables);
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM db_version_storage_test'));
        $factory = $makeFactory();
        // The isolated test classes are not timestamped production migrations.
        foreach ($versions as $version) {
            $factory->getMigrator()->migrate(
                $factory->getMigrationPlanCalculator()->getPlanForVersions([$version], Direction::UP), $config,
            );
        }
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM telegram_generation'));
    }

    public function testMalformedLegacyStepsAbortBeforeSchemaChanges(): void
    {
        require_once __DIR__ . '/../Support/TelegramSqlSchema.php';
        $sql = $this->open('pdo_sqlite');
        \App\Test\Support\TelegramSqlSchema::migrate($sql, Version20260912130000::class);
        $sql->insert('telegram_generation', ['id' => 'a', 'user_id' => 'user', 'thread_id' => 'thread',
            'bot_id' => 'bot', 'update_id' => '1', 'deliveries' => '{"text":{"status":"unknown"}}',
            'created_at' => 1, 'updated_at' => 1, 'revision' => 1]);
        try {
            \App\Test\Support\TelegramSqlSchema::migrate($sql, BackfillDeliveries::class);
            self::fail('Malformed backfill must abort');
        } catch (\Doctrine\Migrations\Exception\AbortMigration) {
            self::assertSame(['telegram_generation'], $sql->createSchemaManager()->listTableNames());
        }
    }

    public function testVerificationRefusesToDropUnmatchedDeliveryData(): void
    {
        require_once __DIR__ . '/../Support/TelegramSqlSchema.php';
        $sql = $this->open('pdo_sqlite');
        \App\Test\Support\TelegramSqlSchema::migrate($sql, Version20260912130000::class);
        $legacy = '{"voice:1":{"status":"sending","attempts":1}}';
        $sql->insert('telegram_generation', ['id' => 'a', 'user_id' => 'user', 'thread_id' => 'thread',
            'bot_id' => 'bot', 'update_id' => '1', 'deliveries' => $legacy,
            'created_at' => 1, 'updated_at' => 1, 'revision' => 1]);
        \App\Test\Support\TelegramSqlSchema::migrate($sql, BackfillDeliveries::class);
        $sql->executeStatement('UPDATE telegram_generation_delivery SET attempts = 2');
        try {
            \App\Test\Support\TelegramSqlSchema::migrate($sql, VerifyDeliveries::class);
            self::fail('Mismatched backfill must abort');
        } catch (\Doctrine\Migrations\Exception\AbortMigration) {
            self::assertSame($legacy, $sql->fetchOne('SELECT deliveries FROM telegram_generation'));
        }
    }

    private function open(string $driver): Connection
    {
        if ($driver === 'pdo_sqlite') {
            return $this->connection = DriverManager::getConnection(['driver' => $driver, 'memory' => true]);
        }
        $port = getenv($driver === 'pdo_mysql' ? 'CLAIRE_STORAGE_MYSQL_PORT' : 'CLAIRE_STORAGE_PGSQL_PORT');
        if ($port === false) {
            self::markTestSkipped('Requires an explicitly isolated SQL server port');
        }
        $params = [
            'driver' => $driver, 'host' => '127.0.0.1', 'port' => (int) $port,
            'user' => $driver === 'pdo_mysql' ? 'root' : 'postgres',
            'password' => 'claire-test-only', 'dbname' => 'claire_test',
        ];
        $this->admin = DriverManager::getConnection($params);
        $this->database = 'claire_storage_test_' . bin2hex(random_bytes(8));
        $this->admin->executeStatement('CREATE DATABASE ' . $this->admin->quoteIdentifier($this->database));
        $params['dbname'] = $this->database;
        return $this->connection = DriverManager::getConnection($params);
    }

    protected function tearDown(): void
    {
        $this->connection?->close();
        if ($this->admin !== null) {
            self::assertStringStartsWith('claire_storage_test_', $this->database);
            $this->admin->executeStatement('DROP DATABASE IF EXISTS ' . $this->admin->quoteIdentifier($this->database));
            $this->admin->close();
        }
    }
}
