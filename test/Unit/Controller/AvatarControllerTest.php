<?php

declare(strict_types=1);

namespace App\Test\Unit\Controller;

use InvalidArgumentException;
use RuntimeException;
use DI\Bridge\Slim\Bridge;
use DI\Container;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Semhoun\SlimSession\Clock\SystemClock;
use Semhoun\SlimSession\SessionConfig;
use Semhoun\SlimSession\SessionManager;
use Semhoun\SlimSession\Storage\InMemorySessionStore;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use App\Services\Auth;
use App\Services\AvatarLibrary;
use App\Services\Session\HttpSession;
use App\Services\Settings;

final class AvatarControllerTest extends TestCase
{
    private Connection $db;
    private AvatarLibrary $library;
    private string $path;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('PRAGMA foreign_keys = ON');
        $this->db->executeStatement('CREATE TABLE avatar (id TEXT PRIMARY KEY, fingerprint TEXT UNIQUE,
            name TEXT, mime TEXT, size_bytes INTEGER, width INTEGER, height INTEGER)');
        $this->db->executeStatement('CREATE TABLE addon (id INTEGER PRIMARY KEY, family TEXT,
            avatar_id TEXT REFERENCES avatar(id) ON DELETE RESTRICT, active INTEGER)');
        $this->path = sys_get_temp_dir() . '/avatars-' . bin2hex(random_bytes(8));
        $this->library = new AvatarLibrary($this->db, $this->path);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->path . '/avatars')) {
            foreach (glob($this->path . '/avatars/*') as $file) {
                unlink($file);
            }
            rmdir($this->path . '/avatars');
            rmdir($this->path);
        }
    }

    private function image(string $format = 'png'): string
    {
        $image = imagecreatetruecolor(800, 200);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 13, 30, 55, 64));
        ob_start();
        ('image' . $format)($image);
        return ob_get_clean();
    }

    public function testVisibilityAndDeletionFollowCurrentAssignments(): void
    {
        $container = new Container();
        $container->set(AvatarLibrary::class, $this->library);
        $app = Bridge::create($container);
        (require Settings::getAppRoot() . '/config/routes/admin.php')($app);
        (require Settings::getAppRoot() . '/config/routes/base.php')($app);
        $clock = new SystemClock();
        $manager = new SessionManager(new InMemorySessionStore($clock), new SessionConfig('test'), $clock);
        $session = new HttpSession($manager->absent());
        $session->create();
        $session->setValues([Auth::AUTHENTICATED => true, Auth::USERID => 'admin']);
        $factory = new ServerRequestFactory();
        $index = $factory->createServerRequest('GET', '/admin/avatars');
        $preview = $factory->createServerRequest('GET', '/admin/avatars/' . str_repeat('a', 32));
        foreach ([$index, $index->withMethod('POST'), $preview, $preview->withMethod('DELETE')] as $request) {
            self::assertSame(401, $app->handle($request)->getStatusCode());
            self::assertSame(403, $app->handle($request->withAttribute('session', $session))->getStatusCode());
        }
        $session->grantAdmin('admin', time() + 300);
        $index = $index->withAttribute('session', $session);
        $post = $index->withMethod('POST');
        self::assertSame(422, $app->handle($post)->getStatusCode());
        $png = $this->image();
        $file = new UploadedFile(new StreamFactory()->createStream($png), '../test.v2.jpg', 'image/jpeg', strlen($png));
        $result = $app->handle($post->withUploadedFiles(['file' => $file]));
        self::assertSame(201, $result->getStatusCode());
        $avatar = json_decode((string) $result->getBody(), true, flags: JSON_THROW_ON_ERROR)['avatar'];
        $id = $avatar['id'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $id);
        self::assertSame(['id' => $id, 'name' => 'test.v2', 'width' => 512, 'height' => 128,
            'usageCount' => 0, 'activeCount' => 0], $avatar);
        self::assertSame(['avatars' => [$avatar]], json_decode((string) $app->handle($index)->getBody(), true,
            flags: JSON_THROW_ON_ERROR));
        $preview = $factory->createServerRequest('GET', '/admin/avatars/' . $id)->withAttribute('session', $session);
        $private = $app->handle($preview);
        self::assertSame(200, $private->getStatusCode());
        self::assertSame('image/png', $private->getHeaderLine('Content-Type'));
        self::assertSame(64, imagecolorat(imagecreatefromstring((string) $private->getBody()), 0, 0) >> 24);
        $public = $factory->createServerRequest('GET', '/avatars/' . $id);
        $check = static function (int $status) use ($app, $public): void {
            $response = $app->handle($public);
            self::assertSame($status, $response->getStatusCode());
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
            self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        };
        $check(404);
        $this->db->insert('addon', ['id' => 1, 'avatar_id' => $id, 'active' => 1, 'family' => 'workflow']);
        $check(404);
        $this->db->update('addon', ['family' => 'brain'], ['id' => 1]);
        $this->db->insert('addon', ['id' => 2, 'avatar_id' => $id, 'active' => 1, 'family' => 'brain']);
        $check(200);
        $this->db->update('addon', ['active' => 0], ['id' => 1]);
        $check(200);
        $avatar['usageCount'] = 2;
        $avatar['activeCount'] = 1;
        self::assertSame($avatar, $this->library->import($png, 'other.png'));
        $this->db->update('addon', ['active' => 0], ['id' => 2]);
        $check(404);
        $delete = $preview->withMethod('DELETE');
        self::assertSame(422, $app->handle($delete)->getStatusCode());
        $delete->getBody()->write(json_encode(['confirm' => $id], JSON_THROW_ON_ERROR));
        self::assertSame(409, $app->handle($delete)->getStatusCode());
        self::assertTrue($this->library->exists($id));
        $this->db->executeStatement('UPDATE addon SET avatar_id = NULL');
        self::assertSame(204, $app->handle($delete)->getStatusCode());
        self::assertFileDoesNotExist($this->path . '/avatars/' . $id);
        self::assertSame([], $this->library->catalog());
    }

    public function testInvalidInputsAndLegacyFormats(): void
    {
        $png = $this->image();
        $huge = substr_replace($png, pack('NN', 4001, 4000), 16, 8);
        foreach (['<svg/>', $this->image('gif'), $png . str_repeat('x', 1_048_576), $huge] as $input) {
            try {
                $this->library->import($input, 'test.png');
                self::fail('Unexpected import');
            } catch (InvalidArgumentException) {
                self::assertSame([], $this->library->catalog());
            }
        }
        foreach (['gif' => 'png', 'webp' => 'webp', 'jpeg' => 'jpeg'] as $format => $expected) {
            $id = $this->library->import($this->image($format), 'test', true)['id'];
            $image = $this->library->read($id, true);
            self::assertSame('image/' . $expected, getimagesizefromstring($image['bytes'])['mime']);
        }
    }

    public function testDeduplicationRejectsCorruptAndMissingStorage(): void
    {
        $png = $this->image();
        $id = $this->library->import($png, 'test')['id'];
        $path = $this->path . '/avatars/' . $id;
        $this->db->insert('addon', ['avatar_id' => $id, 'active' => 1, 'family' => 'brain']);
        file_put_contents($path, str_repeat('x', filesize($path)));
        foreach ([true, false] as $corrupt) {
            if (! $corrupt) {
                unlink($path);
            }
            self::assertFalse($this->library->exists($id));
            self::assertNull($this->library->read($id));
            try {
                $this->library->import($png, 'test');
                self::fail('Missing or corrupted file accepted');
            } catch (RuntimeException) {
                self::assertCount(1, $this->library->catalog());
            }
        }
    }

    public function testReferenceAddedAfterDeletePredicatePreservesFile(): void
    {
        $id = $this->library->import($this->image(), 'test')['id'];
        $this->db->executeStatement("CREATE TRIGGER associate BEFORE DELETE ON avatar
            BEGIN INSERT INTO addon(family, active, avatar_id) VALUES ('brain', 0, OLD.id); END");
        self::assertFalse($this->library->delete($id));
        self::assertTrue($this->library->exists($id));
    }

    public function testFailedInsertLeavesNoFiles(): void
    {
        $this->db->executeStatement("CREATE TRIGGER reject BEFORE INSERT ON avatar
            BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        try {
            $this->library->import($this->image(), 'test');
            self::fail('Insert unexpectedly succeeded');
        } catch (\Doctrine\DBAL\Exception) {
            self::assertSame([], glob($this->path . '/avatars/*'));
        }
    }
}
