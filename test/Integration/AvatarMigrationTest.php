<?php

declare(strict_types=1);

namespace App\Test\Integration;

require_once __DIR__ . '/../Support/StorageMigrationFixtures.php';

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use Migrations\Version20261223220000;
use Migrations\Version20261224210000;
use Migrations\Version20261225213000 as Avatars;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

use App\Test\Support\BackfillAddons;
use App\Test\Support\VerifyAddons;

final class AvatarMigrationTest extends TestCase
{
    private Connection $db;
    private ?Connection $server = null;
    private string $database;

    protected function setUp(): void
    {
        $dsn = getenv('AVATAR_MIGRATION_TEST_DSN');
        if ($dsn) {
            // Use a separate, disposable database per test, never the DSN's own database.
            $params = (new DsnParser())->parse($dsn);
            $this->server = DriverManager::getConnection($params);
            $name = 'avatar_test_' . bin2hex(random_bytes(8));
            $this->server->executeStatement("CREATE DATABASE $name");
            $this->database = $name;
            $this->db = DriverManager::getConnection(['dbname' => $name] + $params);
        } else {
            $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $this->db->executeStatement('PRAGMA foreign_keys = ON');
        }
        $this->migrate(Version20261223220000::class);
        $this->migrate(Version20261224210000::class);
        $this->migrate(BackfillAddons::class);
        $this->migrate(VerifyAddons::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->db->close();
            $this->server->executeStatement("DROP DATABASE $this->database");
        }
    }

    private function migrate(string $class, ?int $limit = null, ?string $afterCopy = null): void
    {
        $migration = new $class($this->db, new NullLogger());
        $migration->up(new Schema());
        foreach (array_slice($migration->getSql(), 0, $limit) as $query) {
            $this->db->executeStatement($query->getStatement(), $query->getParameters());
            if ($afterCopy !== null && str_starts_with($query->getStatement(), 'INSERT INTO avatar_import_pending')) {
                $this->db->executeStatement($afterCopy);
            }
        }
    }

    private function brain(string $id, ?string $source): void
    {
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO addon (id, family, slug, active, version, avatar)
            VALUES (?, 'brain', ?, FALSE, 7, ?)
            SQL, [$id, $id, $source]);
    }

    public function testPostUpImportsOnlyAfterSqlExecution(): void
    {
        $original = getenv('DATA_PATH');
        $path = sys_get_temp_dir() . '/avatar-migration-' . bin2hex(random_bytes(8));
        $this->brain('valid', 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==');
        $this->brain('broken', 'data:image/png;base64,%%');
        putenv('DATA_PATH=' . $path);
        try {
            $schema = new Schema();
            $migration = new Avatars($this->db, new NullLogger());
            $migration->up($schema);
            $migration->postUp($schema);
            self::assertDirectoryDoesNotExist($path);
            foreach ($migration->getSql() as $query) {
                $this->db->executeStatement($query->getStatement(), $query->getParameters());
            }
            $migration->postUp($schema);
            $id = $this->db->fetchOne("SELECT avatar_id FROM addon WHERE id = 'valid' AND version = 8");
            self::assertFileExists($path . '/avatars/' . $id);
            self::assertSame(['broken'], $this->db->fetchFirstColumn('SELECT addon_id FROM avatar_import_pending'));
        } finally {
            putenv($original === false ? 'DATA_PATH' : 'DATA_PATH=' . $original);
            if (is_dir($path . '/avatars')) {
                foreach (glob($path . '/avatars/*') as $file) {
                    unlink($file);
                }
                rmdir($path . '/avatars');
                rmdir($path);
            }
        }
    }

    public function testFreshSchemaRejectsDuplicateFingerprints(): void
    {
        $this->migrate(Avatars::class, 0);
        self::assertFalse($this->db->createSchemaManager()->tablesExist(['avatar']));
        $this->migrate(Avatars::class);
        self::assertSame(0, $this->db->fetchOne('SELECT COUNT(*) FROM avatar_import_pending'));
        $sql = "INSERT INTO avatar VALUES (?, ?, 'portrait', 'image/png', 50, 3, 5)";
        $this->db->executeStatement($sql, [str_repeat('a', 32), str_repeat('b', 64)]);
        $this->expectException(UniqueConstraintViolationException::class);
        $this->db->executeStatement($sql, [str_repeat('c', 32), str_repeat('b', 64)]);
    }

    public function testResumePreservesSourcesRelationsAndIndexes(): void
    {
        $sources = ['a' => ' ', 'b' => '0', 'c' => 'data:image/png;base64,' . str_repeat('X', 70000)];
        foreach ($sources + ['d' => '', 'e' => null] as $id => $source) {
            $this->brain($id, $source);
        }
        $this->db->executeStatement("INSERT INTO addon_welcome VALUES ('a', 0, 'hello')");
        $this->migrate(Avatars::class, 2);
        $this->migrate(Avatars::class, -2);
        $this->migrate(Avatars::class);
        $this->migrate(Avatars::class);

        $table = $this->db->createSchemaManager()->introspectTable('addon');
        self::assertFalse($table->hasColumn('avatar'));
        self::assertTrue($table->hasIndex('idx_addon_avatar'));
        self::assertTrue($table->hasIndex('idx_addon_theme'));
        self::assertSame($sources, $this->db->fetchAllKeyValue(
            'SELECT addon_id, source FROM avatar_import_pending ORDER BY addon_id',
        ));
        self::assertSame('hello', $this->db->fetchOne('SELECT message FROM addon_welcome'));
        $this->db->delete('addon', ['id' => 'a']);
        self::assertSame(0, $this->db->fetchOne('SELECT COUNT(*) FROM addon_welcome'));
        self::assertSame(2, $this->db->fetchOne('SELECT COUNT(*) FROM avatar_import_pending'));

        $id = str_repeat('a', 32);
        $this->db->executeStatement("INSERT INTO avatar VALUES (?, ?, 'image', 'image/png', 10, 1, 1)", [
            $id, str_repeat('b', 64),
        ]);
        $this->db->update('addon', ['avatar_id' => $id], ['id' => 'd']);
        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->db->delete('avatar', ['id' => $id]);
    }

    #[TestWith(["DELETE FROM avatar_import_pending"])]
    #[TestWith(["INSERT INTO avatar_import_pending VALUES ('other', 'extra')"])]
    #[TestWith(["UPDATE avatar_import_pending SET addon_id = 'other'"])]
    #[TestWith(["UPDATE addon SET family = 'workflow'"])]
    public function testMismatchKeepsLegacyColumn(string $sql): void
    {
        $this->brain('agent', 'original');
        $this->brain('other', null);
        try {
            $this->migrate(Avatars::class, afterCopy: $sql);
            self::fail('Unsafe cleanup');
        } catch (UniqueConstraintViolationException) {
            self::assertSame('original', $this->db->fetchOne("SELECT avatar FROM addon WHERE id = 'agent'"));
        }
    }

    public function testAlteredCopyCanBeRepaired(): void
    {
        for ($i = 0; $i <= 100; ++$i) {
            $this->brain(sprintf('agent%03d', $i), 'https://example.org/A ');
        }
        $this->migrate(Avatars::class, -2);
        $key = ['addon_id' => 'agent100'];
        foreach (['https://example.org/a ', 'https://example.org/A'] as $altered) {
            $this->db->update('avatar_import_pending', ['source' => $altered], $key);
            try {
                $this->migrate(Avatars::class);
                self::fail('Altered source accepted');
            } catch (UniqueConstraintViolationException) {
                self::assertSame(101, $this->db->fetchOne('SELECT COUNT(avatar) FROM addon'));
            }
        }
        $this->db->update('avatar_import_pending', ['source' => 'https://example.org/A '], $key);
        $this->migrate(Avatars::class);
        self::assertFalse($this->db->createSchemaManager()->introspectTable('addon')->hasColumn('avatar'));
    }
}
