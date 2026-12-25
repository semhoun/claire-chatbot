<?php

declare(strict_types=1);

namespace App\Test\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\Migrations\Metadata\MigrationPlan;
use Doctrine\Migrations\Metadata\MigrationPlanList;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Direction;
use Doctrine\Migrations\Version\Version;
use Migrations\Version20261223220000;
use Migrations\Version20261224210000;
use Migrations\Version20261224210100;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Yaml\Yaml;

final class ThemeMigrationTest extends TestCase
{
    private string $path;
    private ?Connection $admin = null;
    private string $database;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/themes-' . bin2hex(random_bytes(8));
        mkdir($this->path);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->path . '/*.yaml') as $file) {
            unlink($file);
        }
        rmdir($this->path);
        if ($this->admin !== null) {
            self::assertStringStartsWith('claire_theme_test_', $this->database);
            $this->admin->executeStatement('DROP DATABASE ' . $this->database);
            $this->admin->close();
        }
    }

    private function open(bool $mysql = false): Connection
    {
        $params = ['driver' => 'pdo_sqlite', 'memory' => true];
        if ($mysql) {
            $port = getenv('CLAIRE_STORAGE_MYSQL_PORT');
            if (! $port) {
                self::markTestSkipped('Requires an isolated MariaDB/MySQL test server');
            }
            $params = [
                'driver' => 'pdo_mysql', 'host' => '127.0.0.1', 'port' => (int) $port,
                'user' => 'root', 'password' => 'claire-test-only', 'dbname' => 'claire_test',
            ];
            $admin = DriverManager::getConnection($params);
            $this->database = 'claire_theme_test_' . bin2hex(random_bytes(8));
            $admin->executeStatement('CREATE DATABASE ' . $this->database);
            $this->admin = $admin;
            $params['dbname'] = $this->database;
        }
        $db = DriverManager::getConnection($params);
        $this->migrate($db, new Version20261223220000($db, new NullLogger()));
        $this->migrate($db, new Version20261224210000($db, new NullLogger()));
        return $db;
    }

    private function migrate(Connection $db, ?AbstractMigration $migration = null): void
    {
        $migration ??= new Version20261224210100($db, new NullLogger(), $this->path);
        $factory = DependencyFactory::fromConnection(new ConfigurationArray([]), new ExistingConnection($db));
        $factory->getMetadataStorage()->ensureInitialized();
        $plan = new MigrationPlan(new Version($migration::class), $migration, Direction::UP);
        $factory->getMigrator()->migrate(new MigrationPlanList([$plan], Direction::UP), new MigratorConfiguration());
    }

    public static function drivers(): array
    {
        return ['sqlite' => [false], 'mariadb' => [true]];
    }

    #[DataProvider('drivers')]
    public function testSnapshotAndLegacyRendering(bool $mysql): void
    {
        $db = $this->open($mysql);
        $insert = 'INSERT INTO addon (id, family, slug, active, definition, version) VALUES (?, ?, ?, ?, ?, 3)';
        $slug = 'test_' . str_repeat('a', 59);
        $stem = 'brain-test-' . str_repeat('a', 53);
        file_put_contents("$this->path/$stem.yaml", 'tokens: {}' . "\nvariants: {}");
        $custom = '{"theme":{"preset":"neon","tokens":{"--claire-accent":"red"},"variants":{"effects":"none"}},'
            . '"welcomes":[],"metadata":{}}';
        $db->executeStatement($insert, ['a', 'brain', $slug, 0, $custom]);
        $db->executeStatement($insert, ['b', 'brain', 'bare', 1, '{"theme":{"preset":"light"}}']);
        $db->executeStatement($insert, ['c', 'brain', 'fallback', 1, '{"theme":{"tokens":[]}}']);
        $db->executeStatement($insert, ['d', 'brain', 'implicit', 1, '{}']);
        $db->executeStatement($insert, ['e', 'brain', 'explicit', 1, '{"theme":"dark"}']);
        $db->executeStatement($insert, ['f', 'workflow', 'workflow', 1, $custom]);
        $this->migrate($db);

        $themes = $db->fetchAllKeyValue('SELECT slug, definition FROM theme WHERE active = TRUE AND version = 1');
        self::assertCount(8, $themes);
        foreach (['cyberpunk', 'dark', 'energy', 'light', 'neon', 'romantic'] as $name) {
            $expected = Yaml::parseFile(dirname(__DIR__, 2) . "/config/themes/$name.yaml");
            self::assertEquals($expected, json_decode($themes[$name], true, flags: JSON_THROW_ON_ERROR));
        }
        $expected = Yaml::parseFile(dirname(__DIR__, 2) . '/config/themes/neon.yaml');
        $expected['tokens']['--claire-accent'] = 'red';
        $expected['variants']['effects'] = 'none';
        $generated = substr($stem, 0, 62) . '-2';
        self::assertEquals($expected, json_decode($themes[$generated], true, flags: JSON_THROW_ON_ERROR));
        $addons = $db->fetchAllKeyValue('SELECT id, definition FROM addon');
        $brain = json_decode($addons['a'], flags: JSON_THROW_ON_ERROR);
        self::assertSame($generated, $brain->theme);
        self::assertIsObject($brain->metadata);
        self::assertSame([], $brain->welcomes);
        self::assertSame('light', json_decode($addons['b'], flags: JSON_THROW_ON_ERROR)->theme);
        self::assertSame('cyberpunk', json_decode($addons['c'], flags: JSON_THROW_ON_ERROR)->theme);
        self::assertJsonStringEqualsJsonString($custom, $addons['f']);
        self::assertSame(['a', 'b', 'c'], $db->fetchFirstColumn('SELECT id FROM addon WHERE version = 4 ORDER BY id'));
    }

    public function testLocalDefinitionsReplaceSnapshotsButNeverSqlEdits(): void
    {
        $db = $this->open();
        $db->executeStatement("INSERT INTO theme VALUES ('existing', 'dark', TRUE, ?, 7)", [
            '{"tokens":{},"variants":{"effects":"glow"}}',
        ]);
        foreach (['dark', 'neon', 'custom'] as $slug) {
            file_put_contents("$this->path/$slug.yaml", "tokens: {--claire-accent: blue}\nvariants: {}");
        }
        $db->executeStatement("INSERT INTO addon VALUES ('one', 'brain', 'one', TRUE, ?, 1)", [
            '{"theme":{"preset":"neon","tokens":{"--claire-accent":"blue"}}}',
        ]);
        $db->executeStatement("INSERT INTO addon VALUES ('two', 'brain', 'two', FALSE, ?, 1)", [
            '{"theme":{"preset":"dark","variants":{"effects":"none"}}}',
        ]);
        $this->migrate($db);
        self::assertSame(7, $db->fetchOne("SELECT version FROM theme WHERE id = 'existing'"));
        $themes = $db->fetchAllKeyValue('SELECT slug, definition FROM theme');
        self::assertCount(8, $themes);
        self::assertSame('{"tokens":{"--claire-accent":"blue"},"variants":{"effects":"none"}}',
            $themes['brain-two']);
        self::assertSame('{"tokens":{},"variants":{"effects":"glow"}}', $themes['dark']);
        self::assertSame('{"tokens":{"--claire-accent":"blue"},"variants":{}}', $themes['neon']);
        self::assertSame($themes['neon'], $themes['custom']);
        self::assertSame('{"theme":"neon"}', $db->fetchOne("SELECT definition FROM addon WHERE id = 'one'"));
    }

    #[DataProvider('drivers')]
    public function testAssistantWriteFailureRollsBackThemes(bool $mysql): void
    {
        $db = $this->open($mysql);
        $db->executeStatement("INSERT INTO addon VALUES ('one', 'brain', 'one', TRUE, ?, 1)", [
            '{"theme":{"tokens":{"--claire-accent":"blue"}}}',
        ]);
        $db->executeStatement($mysql
            ? "CREATE TRIGGER fail_update BEFORE UPDATE ON addon FOR EACH ROW SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'forced failure'"
            : "CREATE TRIGGER fail_update BEFORE UPDATE ON addon BEGIN SELECT RAISE(ABORT, 'forced failure'); END");
        try {
            $this->migrate($db);
            self::fail('Expected database failure');
        } catch (DriverException $error) {
            self::assertStringContainsString('forced failure', $error->getMessage());
        }
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM theme'));
        self::assertSame(1, (int) $db->fetchOne('SELECT version FROM addon'));
    }

    public static function invalidThemes(): array
    {
        return [['"missing"'], ['null'], ['{"preset":null}'], ['{"variants":[1]}'], ['{"extra":true}'],
            ['{"tokens":{"--claire-accent":"url(bad)"}}']];
    }

    #[DataProvider('invalidThemes')]
    public function testInvalidAssistantPreventsAllWrites(string $theme): void
    {
        $db = $this->open();
        $db->executeStatement(
            "INSERT INTO addon VALUES ('a', 'brain', 'a', TRUE, ?, 1), ('z', 'brain', 'z', FALSE, ?, 1)",
            ['{"theme":{"preset":"neon"}}', '{"theme":' . $theme . '}']);
        try {
            $this->migrate($db);
            self::fail('Expected import to abort');
        } catch (AbortMigration $error) {
            self::assertStringContainsString('brain z', $error->getMessage());
        }
        self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM theme'));
        self::assertSame(1, $db->fetchOne('SELECT MAX(version) FROM addon'));
    }

    public function testInvalidYamlStopsImport(): void
    {
        $db = $this->open();
        file_put_contents("$this->path/invalid.yaml", "tokens: []\nvariants: {}");
        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessage('invalid.yaml');
        $this->migrate($db);
    }
}
