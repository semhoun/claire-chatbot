<?php

declare(strict_types=1);

namespace App\Test\Integration;

require_once __DIR__ . '/../Support/StorageMigrationFixtures.php';

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Migrations\Version20261223220000;
use Migrations\Version20261224210000;
use App\Test\Support\BackfillAddons;
use App\Test\Support\VerifyAddons;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

use App\Entity\Addon;
use App\Services\Settings;

final class AddonMigrationTest extends TestCase
{
    private const array BRAIN = [
        'name' => 'Reader', 'type' => 'rag', 'instruction' => "Read\nthis", 'avatar' => '',
        'description' => '0', 'theme' => 'blue', 'welcomes' => ['repeat', 'other', 'repeat'],
    ];
    private const array WORKFLOW = [
        'label' => 'Draw',
        'workflow' => ' {"1":{"class_type":"Draw","inputs":{"text":"{{PROMPT}}","seed":{{SEED}}}}} ',
    ];

    private Connection $db;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('PRAGMA foreign_keys = ON');
        $this->migrate(Version20261223220000::class);
        $this->migrate(Version20261224210000::class);
        $this->db->executeStatement("INSERT INTO theme VALUES ('t', 'blue', TRUE, '{}', 1)");
        foreach (['brain' => self::BRAIN, 'workflow' => self::WORKFLOW] as $family => $definition) {
            $this->db->executeStatement("INSERT INTO addon VALUES (?, ?, 'custom', FALSE, ?, 5)", [
                $family, $family, json_encode($definition, JSON_THROW_ON_ERROR),
            ]);
        }
    }

    private function migrate(string $class): void
    {
        $migration = new $class($this->db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->db->executeStatement($query->getStatement(), $query->getParameters());
        }
    }

    public function testRoundTripAndAtomicReplacement(): void
    {
        $this->migrate(BackfillAddons::class);
        $this->migrate(VerifyAddons::class);
        $this->migrate(\Migrations\Version20261225213000::class);
        $row = $this->db->fetchAssociative("SELECT * FROM addon WHERE id = 'brain'");
        self::assertArrayNotHasKey('definition', $row);
        self::assertSame('t', $row['theme_id']);
        $config = ORMSetup::createAttributeMetadataConfiguration([Settings::getAppRoot() . '/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $addons = (new EntityManager($this->db, $config))->getRepository(Addon::class);
        $brain = $addons->byId('brain');
        self::assertSame(5, $brain['version']);
        self::assertFalse($brain['active']);
        self::assertSame(self::WORKFLOW, $addons->byId('workflow')['definition']);
        $definition = self::BRAIN;
        unset($definition['avatar']);
        $definition['avatarId'] = null;
        foreach ($definition as $key => $value) {
            self::assertSame($value, $brain['definition'][$key]);
        }

        $this->db->executeStatement(<<<'SQL'
            CREATE TRIGGER reject_second BEFORE INSERT ON addon_welcome WHEN NEW.ordinal = 1
            BEGIN SELECT RAISE(ABORT, 'forced failure'); END
            SQL);
        try {
            $addons->revise('brain', 5, true, ['welcomes' => ['a', 'b']] + $definition);
            self::fail('Expected child insert to fail');
        } catch (Exception $exception) {
            self::assertStringContainsString('forced failure', $exception->getMessage());
        }
        self::assertSame($brain, $addons->byId('brain'));
        $edit = ['name' => 'New', 'instruction' => 'Test', 'welcomes' => ['last']];
        self::assertTrue($addons->revise('brain', 5, true, $edit));
        self::assertFalse($addons->revise('brain', 5, false, $definition));
        $updated = $addons->active('brain')['custom']['definition'];
        self::assertSame(['last'], $updated['welcomes']);
        self::assertArrayNotHasKey('theme', $updated);
        self::assertSame('agent', $updated['type']);
        $this->db->delete('addon', ['id' => 'brain']);
        self::assertSame(0, $this->db->fetchOne('SELECT COUNT(*) FROM addon_welcome'));
    }

    #[TestWith(["UPDATE addon SET workflow = 'different' WHERE family = 'workflow'"])]
    #[TestWith(['UPDATE addon SET theme_id = NULL'])]
    #[TestWith(['DELETE FROM addon_welcome WHERE ordinal = 1'])]
    public function testMismatchKeepsLegacyColumn(string $sql): void
    {
        $this->migrate(BackfillAddons::class);
        $this->db->executeStatement($sql);
        try {
            $this->migrate(VerifyAddons::class);
            self::fail('Cleanup should have aborted');
        } catch (AbortMigration) {
            self::assertSame(2, $this->db->fetchOne('SELECT COUNT(definition) FROM addon'));
        }
    }

    #[TestWith(['{'])]
    #[TestWith(['{"name":"x","instruction":"a","theme":"missing"}'])]
    #[TestWith(['{"name":"x","instruction":"a","welcomes":{"0":"not a list"}}'])]
    #[TestWith(['{"name":"x","instruction":"a","unexpected":true}'])]
    public function testUnrepresentableDataStopsBackfill(string $definition): void
    {
        $this->db->update('addon', compact('definition'), ['id' => 'brain']);
        $this->expectException(AbortMigration::class);
        $this->migrate(BackfillAddons::class);
    }
}
