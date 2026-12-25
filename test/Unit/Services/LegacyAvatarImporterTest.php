<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

use App\Services\LegacyAvatarImporter;
use App\Services\AvatarLibrary;
use App\Services\RagUrlFetcher;
use App\Services\RagUrlTransport;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Migrations\Version20261223220100;
use Migrations\Version20261225213000;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

final class LegacyAvatarImporterTest extends TestCase
{
    private Connection $db;
    private string $path;
    private AvatarLibrary $library;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('CREATE TABLE avatar (id TEXT PRIMARY KEY, fingerprint TEXT UNIQUE,
            name TEXT, mime TEXT, size_bytes INTEGER, width INTEGER, height INTEGER)');
        $this->db->executeStatement('CREATE TABLE addon (id TEXT PRIMARY KEY, slug TEXT, family TEXT,
            active INTEGER DEFAULT 0, avatar_id TEXT, version INTEGER DEFAULT 1)');
        $this->db->executeStatement('CREATE TABLE avatar_import_pending (addon_id TEXT PRIMARY KEY, source TEXT)');
        $this->path = sys_get_temp_dir() . '/avatars-import-' . bin2hex(random_bytes(8));
        mkdir($this->path);
        $this->library = new AvatarLibrary($this->db, $this->path);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->path . '/avatars/*') as $file) {
            unlink($file);
        }
        if (is_dir($this->path . '/avatars')) {
            rmdir($this->path . '/avatars');
        }
        rmdir($this->path);
    }

    private function seed(string $slug, string $source): void
    {
        $this->db->insert('addon', ['id' => $slug, 'slug' => $slug, 'family' => 'brain']);
        $this->db->insert('avatar_import_pending', ['addon_id' => $slug, 'source' => $source]);
    }

    private function runImport(RagUrlTransport $transport): string
    {
        $importer = new LegacyAvatarImporter(
            $this->db, $this->library, new RagUrlFetcher($transport), Version20261225213000::THANOS_PNG_BASE64,
        );
        $messages = [];
        $importer->run(static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });
        return implode("\n", $messages);
    }

    public function testOfficialSourcesAndGifImportOfflineOnce(): void
    {
        $definitions = (new ReflectionClass(Version20261223220100::class))->getConstant('DEFINITIONS')['brain'];
        foreach ($definitions as $slug => $brain) {
            $this->seed($slug, $brain['avatar']);
        }
        $this->seed('gif', 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==');
        $transport = $this->createMock(RagUrlTransport::class);
        $transport->expects(self::never())->method('resolve');
        $transport->expects(self::never())->method('get');
        $report = $this->runImport($transport);
        self::assertStringContainsString('animation lost', $report);
        self::assertSame([], $this->db->fetchFirstColumn('SELECT addon_id FROM avatar_import_pending'));
        $ids = $this->db->fetchFirstColumn('SELECT avatar_id FROM addon WHERE version = 2');
        self::assertCount(5, $ids);
        foreach ($ids as $id) {
            self::assertSame('image/png', $this->library->read($id, true)['mime']);
        }
        self::assertStringContainsString('Imported: 0', $this->runImport($transport));
        $this->seed('changed', $definitions['thanos']['avatar'] . ' ');
        $this->seed('broken', 'data:image/png;base64,%%');
        $report = $this->runImport($transport);
        self::assertStringContainsString('changed: unsupported', $report);
        self::assertStringContainsString('broken: invalid base64', $report);
        self::assertStringContainsString('pending: 2', $report);
    }

    public function testRemoteResultsIncludingFailuresAreSharedAndRedacted(): void
    {
        foreach (['a', 'b', 'c', 'd'] as $slug) {
            $this->seed($slug, 'https://example.com/' . ($slug < 'c' ? 'missing' : 'ok') . '?secret');
        }
        $this->seed('private', 'http://127.0.0.1/secret');
        $transport = $this->createMock(RagUrlTransport::class);
        $transport->expects(self::exactly(2))->method('resolve')->willReturn(['93.184.216.34']);
        $transport->expects(self::exactly(2))->method('get')->willReturnCallback(static function (string $url): array {
            if (str_contains($url, 'missing')) {
                throw new RuntimeException($url);
            }
            return ['status' => 200, 'location' => '',
                'body' => base64_decode(Version20261225213000::THANOS_PNG_BASE64, true)];
        });
        $report = $this->runImport($transport);
        self::assertStringNotContainsString('secret', $report);
        self::assertStringContainsString('Imported: 2; failed: 3; pending: 3', $report);
        self::assertSame(1, $this->db->fetchOne('SELECT COUNT(DISTINCT avatar_id) FROM addon'));
    }

    public function testAdminRemovalWinsDuringDownload(): void
    {
        $this->seed('edit', 'https://93.184.216.34/avatar');
        $transport = $this->createMock(RagUrlTransport::class);
        $transport->expects(self::once())->method('get')->willReturnCallback(function (): array {
            $this->db->executeStatement('UPDATE addon SET version = 2');
            $this->db->executeStatement('DELETE FROM avatar_import_pending');
            return ['status' => 200, 'location' => '',
                'body' => base64_decode(Version20261225213000::THANOS_PNG_BASE64, true)];
        });
        self::assertStringContainsString('version conflict', $this->runImport($transport));
        self::assertNull($this->db->fetchOne('SELECT avatar_id FROM addon'));
        self::assertSame(2, $this->db->fetchOne('SELECT version FROM addon'));
    }

    public function testRollbackAndRetryReusePersistedImage(): void
    {
        $this->seed('retry', 'data:image/png;base64,' . Version20261225213000::THANOS_PNG_BASE64);
        $this->db->executeStatement("CREATE TRIGGER stop BEFORE DELETE ON avatar_import_pending
            BEGIN SELECT RAISE(ABORT, 'interrupted'); END");
        self::assertStringContainsString('failed: 1', $this->runImport(new RagUrlTransport()));
        self::assertNull($this->db->fetchOne('SELECT avatar_id FROM addon'));
        self::assertSame(1, $this->db->fetchOne('SELECT version FROM addon'));
        $id = $this->db->fetchOne('SELECT id FROM avatar');
        $this->db->executeStatement('DROP TRIGGER stop');
        self::assertStringContainsString('failed: 0', $this->runImport(new RagUrlTransport()));
        self::assertSame($id, $this->db->fetchOne('SELECT avatar_id FROM addon'));
        self::assertSame(0, $this->db->fetchOne('SELECT COUNT(*) FROM avatar_import_pending'));
    }
}
