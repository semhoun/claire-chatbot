<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

require_once __DIR__ . '/../../Support/StorageMigrationFixtures.php';

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use App\Test\Support\BackfillPreferences as Backfill;
use App\Test\Support\VerifyPreferences as Verify;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

use App\Entity\User;
use App\Services\Session\TelegramSession;
use App\Services\Settings;
use App\Services\TelegramService;

final class PreferenceMigrationTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('PRAGMA foreign_keys = ON');
        $this->db->executeStatement('CREATE TABLE account (id TEXT NOT NULL, telegram_id TEXT UNIQUE,
            params TEXT, first_name TEXT, last_name TEXT, email TEXT, picture BLOB)');
        $this->db->executeStatement('CREATE TABLE telegram_session (id INTEGER PRIMARY KEY, telegram_id TEXT UNIQUE,
            session_data TEXT NOT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
        $this->db->insert('account', ['id' => 'owner', 'telegram_id' => '42',
            'params' => '{"brain_avatar":"local","audio_enabled":false,"extension":{"n":1}}']);
        $this->db->insert('account', ['id' => 'empty']);
        $this->db->insert('telegram_session', ['telegram_id' => '42', 'session_data' => json_encode([
            'telegram_id' => '42', 'logged' => true, 'user_id' => 'owner', 'threadId' => 'thread',
            'brain_avatar' => 'local', 'comfyui_workflow' => 'override', 'audio_enabled' => false,
            'user_info' => ['displayName' => 'Test'],
        ], JSON_THROW_ON_ERROR)]);
    }

    public function testBackfillOrmStaleWritesAndRollback(): void
    {
        $this->migrate(Backfill::class);
        $this->migrate(Verify::class);
        self::assertNotContains('params', $this->db->fetchFirstColumn(
            "SELECT name FROM pragma_table_info('account')",
        ));
        self::assertNotContains('session_data', $this->db->fetchFirstColumn(
            "SELECT name FROM pragma_table_info('telegram_session')",
        ));
        foreach (['account_preference', 'telegram_session'] as $table) {
            foreach (['brain_avatar', 'comfyui_workflow'] as $column) {
                $plan = $this->db->fetchAssociative(
                    "EXPLAIN QUERY PLAN SELECT 1 FROM $table WHERE $column = ? LIMIT 1", ['local'],
                );
                self::assertStringContainsString('SEARCH', $plan['detail']);
            }
        }
        $config = ORMSetup::createAttributeMetadataConfiguration([Settings::getAppRoot() . '/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $em = new EntityManager($this->db, $config);
        $user = $em->find(User::class, 'owner');
        self::assertNull($em->find(User::class, 'empty')->getParams());
        self::assertFalse($user->getParams()['audio_enabled']);
        self::assertSame(['n' => 1], $user->getParams()['extension']);
        $session = new TelegramSession($em);
        $session->load('42');
        self::assertFalse($session->has('brain_avatar'));
        $session->inherit($user->getParams() + ['comfyui_workflow' => 'shared']);
        self::assertSame('local', $session->get('brain_avatar'));
        self::assertSame('override', $session->all()['comfyui_workflow']);
        self::assertSame('thread', $session->get('threadId'));
        self::assertTrue($session->get('logged'));
        $this->db->update('telegram_session', ['comfyui_workflow' => null], ['telegram_id' => '42']);
        $session->set('threadId', 'next');
        $session->save();
        self::assertNull($this->db->fetchOne('SELECT comfyui_workflow FROM telegram_session'));
        self::assertNull($this->db->fetchOne('SELECT brain_avatar FROM telegram_session'));
        $this->migrate(Verify::class, 'down');
        $this->migrate(Backfill::class, 'down');
        $data = json_decode($this->db->fetchOne('SELECT session_data FROM telegram_session'), true,
            flags: JSON_THROW_ON_ERROR);
        self::assertSame('next', $data['threadId']);
        self::assertSame('local', $data['brain_avatar']);
        self::assertSame('Test', $data['user_info']['displayName']);
        self::assertFalse($data['audio_enabled']);
    }

    public function testCorruptedBackfillStopsBeforeDroppingDocuments(): void
    {
        $this->migrate(Backfill::class);
        $this->db->executeStatement('UPDATE telegram_session SET thread_id = NULL');
        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessage('thread_id');
        $this->migrate(Verify::class);
    }

    public function testSharedSettingsFollowAccountWithoutCopyingIntoSession(): void
    {
        $this->migrate(Backfill::class);
        $this->migrate(Verify::class);
        $config = ORMSetup::createAttributeMetadataConfiguration([Settings::getAppRoot() . '/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $em = new EntityManager($this->db, $config);
        $session = new TelegramSession($em);
        $service = new \ReflectionClass(TelegramService::class)->newInstanceWithoutConstructor();
        $dependencies = ['entityManager' => $em, 'telegramSession' => $session, 'settings' => new Settings([])];
        foreach ($dependencies as $key => $obj) {
            new \ReflectionProperty(TelegramService::class, $key)->setValue($service, $obj);
        }
        self::assertTrue($service->manageSession('42'));
        self::assertTrue($service->updateUserSetting('long_term_memory_enabled', true));
        self::assertSame(1, $this->db->fetchOne(
            "SELECT long_term_memory_enabled FROM account_preference WHERE account_id = 'owner'",
        ));
        self::assertNull($this->db->fetchOne('SELECT long_term_memory_enabled FROM telegram_session'));
        $this->db->update('account_preference', ['brain_avatar' => 'changed'], ['account_id' => 'owner']);
        self::assertTrue($service->manageSession('42'));
        self::assertSame('changed', $session->get('brain_avatar'));
        self::assertTrue($session->get('long_term_memory_enabled'));
        self::assertSame('override', $session->get('comfyui_workflow'));
    }

    public function testInvalidLegacyDataAborts(): void
    {
        $this->db->executeStatement("UPDATE account SET params = '{'");
        $this->expectException(AbortMigration::class);
        $this->migrate(Backfill::class);
    }

    private function migrate(string $class, string $direction = 'up'): void
    {
        $migration = new $class($this->db, new NullLogger());
        $migration->$direction(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }
}
