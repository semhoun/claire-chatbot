<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Semhoun\SlimSession\Clock\SystemClock;
use Semhoun\SlimSession\Exception\LockTimeoutException;
use Semhoun\SlimSession\Exception\SessionNotFoundException;
use Semhoun\SlimSession\Exception\StorageUnavailableException;
use Semhoun\SlimSession\Exception\WriteConflictException;
use Semhoun\SlimSession\Http\HttpConfig;
use Semhoun\SlimSession\Http\SessionGuard;
use Semhoun\SlimSession\Http\SessionMiddleware;
use Semhoun\SlimSession\Jwt\JwtService;
use Semhoun\SlimSession\SessionConfig;
use Semhoun\SlimSession\SessionManager;
use Semhoun\SlimSession\Storage\RedisSessionStore;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class HttpSessionRedisTest extends TestCase
{
    private ?\Redis $redis = null;
    private string $namespace;
    private RedisSessionStore $store;
    private SessionManager $manager;

    protected function setUp(): void
    {
        if (getenv('OIDC_ISOLATED_REDIS_TEST') !== '1') {
            self::markTestSkipped('Explicit isolated Redis opt-in required.');
        }
        self::assertTrue(extension_loaded('redis'));
        $this->redis = new \Redis();
        self::assertTrue($this->redis->connect('127.0.0.1', 16389, 2));
        $this->redis->setOption(\Redis::OPT_READ_TIMEOUT, 2);
        $this->namespace = 'claire-test-' . bin2hex(random_bytes(12));
        $this->store = new RedisSessionStore($this->redis, 'claire_migration_test');
        $this->manager = new SessionManager(
            $this->store,
            new SessionConfig($this->namespace, leaseMilliseconds: 100, acquisitionTimeoutMilliseconds: 0),
            new SystemClock()
        );
    }

    protected function tearDown(): void
    {
        if ($this->redis !== null) {
            if (!$this->redis->isConnected()) {
                $this->redis->connect('127.0.0.1', 16389, 2);
            }
            $iterator = null;
            do {
                $keys = $this->redis->scan($iterator, 'claire_migration_test:' . $this->namespace . ':*', 100);
                if (is_array($keys) && $keys !== []) {
                    $this->redis->del(...$keys);
                }
            } while ($iterator !== 0);
            $this->redis->close();
        }
        parent::tearDown();
    }

    public function testConcurrentAdmissionCannotAcquireHeldLease(): void
    {
        $session = $this->manager->create(['value' => 'initial']);
        $id = $session->record()->id;
        try {
            $this->manager->load($id);
            self::fail('Concurrent load must not bypass lease.');
        } catch (LockTimeoutException) {
            self::assertSame('initial', $this->store->read($this->namespace, $id)->data['value']);
        } finally {
            $session->discard();
        }
    }

    public function testExpiredLeaseCannotSaveOrResurrectChanges(): void
    {
        $session = $this->manager->create(['value' => 'initial']);
        $id = $session->record()->id;
        $session->set('value', 'uncommitted');
        usleep(150_000);
        $successor = $this->manager->load($id);
        $successor->set('value', 'committed');
        $successor->saveAndClose();
        try {
            $session->saveAndClose();
            self::fail('An expired lease must not save.');
        } catch (WriteConflictException) {
            self::assertSame('committed', $this->store->read($this->namespace, $id)->data['value']);
        }
    }

    public function testRotationAndDestructionRevokeOriginalIdentity(): void
    {
        $session = $this->manager->create(['user_id' => 42]);
        $old = $session->record()->id;
        $session->rotate();
        $new = $session->record()->id;
        self::assertNotSame($old, $new);
        self::assertNull($this->store->read($this->namespace, $old));
        self::assertSame(42, $this->store->read($this->namespace, $new)->data['user_id']);
        $session->destroy();
        self::assertNull($this->store->read($this->namespace, $new));
        $this->expectException(SessionNotFoundException::class);
        $this->manager->load($new);
    }

    public function testAbsoluteExpiryCannotBeExtendedByActivity(): void
    {
        $manager = new SessionManager(
            $this->store,
            new SessionConfig($this->namespace, idleLifetime: 5, absoluteLifetime: 1),
            new SystemClock()
        );
        $session = $manager->create();
        $record = $session->record();
        $session->saveAndClose();
        self::assertSame($record->absoluteExpiresAt, $this->store->read($this->namespace, $record->id)->idleExpiresAt);
        usleep(1_100_000);
        self::assertNull($this->store->read($this->namespace, $record->id));
        $this->expectException(SessionNotFoundException::class);
        $manager->load($record->id);
    }

    public function testRedisOperationFailureFailsClosed(): void
    {
        $session = $this->manager->create();
        $id = $session->record()->id;
        $session->saveAndClose();
        $username = $this->namespace;
        $password = bin2hex(random_bytes(16));
        $this->redis->rawCommand('ACL', 'SETUSER', $username, 'on', '>' . $password, '-@all');
        $restricted = new \Redis();
        try {
            $restricted->connect('127.0.0.1', 16389, 2);
            $restricted->auth([$username, $password]);
            $store = new RedisSessionStore($restricted, 'claire_migration_test');
            $this->expectException(StorageUnavailableException::class);
            $store->read($this->namespace, $id);
        } finally {
            $restricted->close();
            $this->redis->rawCommand('ACL', 'DELUSER', $username);
        }
    }

    public function testFailedCommitDoesNotEmitCredential(): void
    {
        $jwt = new JwtService(new SystemClock(), 'claire-test', 'claire-http-test', ['v2' => str_repeat('s', 32)], 'v2');
        $middleware = new SessionMiddleware(
            $this->manager,
            $jwt,
            new HttpConfig('header', 'https://claire.test', credentialHeader: 'X-Claire-Auth', responseTokenHeader: 'X-Claire-Token'),
            new SystemClock(),
            new ResponseFactory()
        );
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $context = $request->getAttribute(SessionGuard::ATTRIBUTE);
                $context->create(['user_id' => 42]);
                usleep(150_000);
                return new Response();
            }
        };
        $response = $middleware->process(
            new ServerRequestFactory()->createServerRequest('POST', 'https://claire.test/auth/embed/exchange'),
            $handler
        );
        self::assertSame(409, $response->getStatusCode());
        self::assertFalse($response->hasHeader('X-Claire-Token'));
        self::assertFalse($response->hasHeader('X-Session-Token-Expires-At'));
    }
}
