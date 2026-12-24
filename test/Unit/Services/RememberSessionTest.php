<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

use App\Controller\AuthController;
use App\Middleware\HttpSessionMiddleware;
use App\Renderer\VueShell;
use App\Services\Auth;
use App\Services\ChatGenerationState;
use App\Services\JwtTokenService;
use App\Services\OidcClient;
use App\Services\OidcTransaction;
use App\Services\RedisClient;
use App\Services\RememberSession;
use App\Services\Session\HttpSession;
use App\Services\Session\InMemorySession;
use App\Services\Session\SessionInterface;
use App\Services\Settings;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Semhoun\SlimSession\Clock\SystemClock;
use Semhoun\SlimSession\Http\HttpConfig;
use Semhoun\SlimSession\Http\SessionMiddleware;
use Semhoun\SlimSession\Jwt\JwtService;
use Semhoun\SlimSession\SessionConfig;
use Semhoun\SlimSession\SessionManager;
use Semhoun\SlimSession\Storage\InMemorySessionStore;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class RememberSessionTest extends TestCase
{
    private array $records = [];
    private RememberSession $remember;
    private JwtService $jwt;
    private SessionMiddleware $library;
    private HttpSessionMiddleware $adapter;
    private AuthController $controller;
    private InMemorySessionStore $store;
    private SessionManager $manager;

    protected function setUp(): void
    {
        $redis = $this->createStub(RedisClient::class);
        $redis->method('setex')->willReturnCallback(function (string $key, int $ttl, string $value): bool {
            self::assertSame(RememberSession::TTL, $ttl);
            $this->records[$key] = $value;
            return true;
        });
        $redis->method('get')->willReturnCallback(fn (string $key): string|false => $this->records[$key] ?? false);
        $redis->method('del')->willReturnCallback(function (string $key): int {
            $exists = isset($this->records[$key]);
            unset($this->records[$key]);
            return (int) $exists;
        });
        $settings = new Settings(['redis' => ['prefix' => 'test:'], 'session' => [
            'canonical_origin' => 'https://claire.test', 'lifetime' => 86400,
            'jwt' => ['secret' => str_repeat('s', 32)],
        ]]);
        $this->remember = new RememberSession($redis, $settings);
        $clock = new SystemClock();
        $config = new SessionConfig('test');
        $this->store = new InMemorySessionStore($clock);
        $this->manager = new SessionManager($this->store, $config, $clock);
        $this->jwt = new JwtService($clock, 'issuer', 'audience', ['key' => str_repeat('s', 32)], 'key');
        $this->library = new SessionMiddleware($this->manager, $this->jwt,
            new HttpConfig('header', 'https://claire.test', credentialHeader: 'X-Claire-Auth',
                responseTokenHeader: 'X-Claire-Token'), $clock, new ResponseFactory(),
            static fn ($request): bool => ! in_array(basename($request->getUri()->getPath()), ['status', 'refresh'], true));
        $this->adapter = new HttpSessionMiddleware($this->remember);
        $auth = $this->createStub(Auth::class);
        $auth->method('restore')->willReturnCallback(static function (SessionInterface $session, string $id): bool {
            $session->setValues([Auth::USERID => $id, Auth::AUTHENTICATED => true]);
            return true;
        });
        $oidc = new \ReflectionClass(OidcClient::class)->newInstanceWithoutConstructor();
        new \ReflectionProperty(OidcClient::class, 'settings')->setValue($oidc, $settings);
        $this->controller = new AuthController(new NullLogger(), $oidc,
            $auth, new JwtTokenService($settings), new VueShell(), new OidcTransaction($redis),
            $this->createStub(EntityManager::class), new ChatGenerationState($redis, $settings),
            $this->remember, $this->jwt);
    }

    private function cookie(): string
    {
        $session = new InMemorySession([Auth::USERID => 'user-1', Auth::AUTHENTICATED => true]);
        $cookie = $this->remember->issue($session);
        self::assertStringContainsString('Max-Age=604800; Secure; HttpOnly; SameSite=Lax', $cookie);
        return explode(';', explode('=', $cookie, 2)[1], 2)[0];
    }

    private function request(string $path, ?string $cookie = null): ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest('POST', 'https://claire.test' . $path)
            ->withHeader('Origin', 'https://claire.test')->withHeader('X-Claire-Remember', '1')
            ->withHeader('Sec-Fetch-Site', 'same-origin')
            ->withCookieParams($cookie === null ? [] : [RememberSession::COOKIE => $cookie]);
    }

    private function dispatch(ServerRequestInterface $request, string $action): \Psr\Http\Message\ResponseInterface
    {
        $controller = $this->createStub(RequestHandlerInterface::class);
        $controller->method('handle')->willReturnCallback(fn ($request) => $this->controller->$action($request, new Response()));
        $adapter = $this->createStub(RequestHandlerInterface::class);
        $adapter->method('handle')->willReturnCallback(fn ($request) => $this->adapter->process($request, $controller));
        return $this->library->process($request, $adapter);
    }

    public function testRestorationCreatesIndependentSessionsAndLogoutRevokesBoth(): void
    {
        $cookie = $this->cookie();
        $before = $this->records;
        $request = $this->request('/auth/remember', $cookie);
        $response = $this->dispatch($request, 'remember');
        self::assertSame(204, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertSame($before, $this->records);
        $first = $response->getHeaderLine('X-Claire-Token');
        $second = $this->dispatch($request, 'remember')->getHeaderLine('X-Claire-Token');
        self::assertNotSame($this->jwt->verify($first)->sessionId, $this->jwt->verify($second)->sessionId);
        $logout = $this->dispatch($this->request('/logout', $cookie)->withHeader('X-Claire-Auth', 'Bearer ' . $first), 'logout');
        self::assertSame(204, $logout->getStatusCode());
        self::assertSame([], $this->records);
        self::assertFalse($logout->hasHeader('X-Claire-Token'));
        self::assertNull($this->store->read('test', $this->jwt->verify($first)->sessionId));
        foreach ([$first, $second] as $token) {
            self::assertSame(401, $this->dispatch($this->request('/auth/status')->withHeader('X-Claire-Auth', 'Bearer ' . $token), 'status')->getStatusCode());
        }
    }

    public function testRestorationNeverExtendsOriginalDeadline(): void
    {
        $cookie = $this->cookie();
        $deadline = time() + 30;
        $this->records[array_key_first($this->records)] = json_encode(['user_id' => 'user-1', 'expires' => $deadline], JSON_THROW_ON_ERROR);
        $response = $this->dispatch($this->request('/auth/remember', $cookie), 'remember');
        $token = $this->jwt->verify($response->getHeaderLine('X-Claire-Token'));
        self::assertSame($deadline, $token->expiresAt);
        self::assertSame($deadline, $this->store->read('test', $token->sessionId)->absoluteExpiresAt);
        self::assertSame((string) $deadline, $response->getHeaderLine('X-Session-Absolute-Expires-At'));
    }

    public function testRememberDeadlinePassingDuringAcquisitionReturnsUnauthorizedWithoutCredential(): void
    {
        $cookie = $this->cookie();
        $deadline = time() + 30;
        $this->records[array_key_first($this->records)] = json_encode(
            ['user_id' => 'user-1', 'expires' => $deadline], JSON_THROW_ON_ERROR
        );
        $clock = new class implements \Psr\Clock\ClockInterface {
            public int $timestamp;
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable()->setTimestamp($this->timestamp);
            }
        };
        $clock->timestamp = time();
        $real = new InMemorySessionStore($clock);
        $store = $this->createMock(\Semhoun\SlimSession\Storage\SessionStore::class);
        $store->expects(self::once())->method('acquire')->willReturnCallback(
            static function (...$arguments) use ($clock, $deadline, $real) {
                $clock->timestamp = $deadline;
                return $real->acquire(...$arguments);
            }
        );
        $store->expects(self::never())->method('create');
        $store->expects(self::once())->method('release')->willReturnCallback($real->release(...));
        $this->library = new SessionMiddleware(new SessionManager($store, new SessionConfig('test'), $clock),
            $this->jwt, new HttpConfig('header', 'https://claire.test', credentialHeader: 'X-Claire-Auth',
                responseTokenHeader: 'X-Claire-Token'), $clock, new ResponseFactory());

        $response = $this->dispatch($this->request('/auth/remember', $cookie), 'remember');

        self::assertSame(401, $response->getStatusCode());
        self::assertFalse($response->hasHeader('X-Claire-Token'));
        self::assertStringContainsString('Max-Age=0', $response->getHeaderLine('Set-Cookie'));
    }

    public function testStatusAbsentDoesNotCreateSessionOrCredential(): void
    {
        $response = $this->dispatch($this->request('/auth/status')->withMethod('GET'), 'status');
        self::assertSame(['authenticated' => false, 'transport' => 'header'], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));
        self::assertFalse($response->hasHeader('X-Claire-Token'));
    }

    public function testRestoreRejectsOldCredentialAndCrossOrigin(): void
    {
        $cookie = $this->cookie();
        $request = $this->request('/auth/remember', $cookie);
        foreach ([$request->withMethod('GET'), $request->withoutHeader('Origin'),
            $request->withHeader('Origin', 'https://evil.test'), $request->withoutHeader('X-Claire-Remember'),
            $request->withHeader('Sec-Fetch-Site', 'same-site')] as $forbidden) {
            self::assertSame(403, $this->dispatch($forbidden, 'remember')->getStatusCode());
        }
        self::assertSame(401, $this->dispatch($request->withHeader('X-Claire-Auth', 'expired'), 'remember')->getStatusCode());
    }

    public function testHeaderOnlyEmbedLogoutNeedsNoCookie(): void
    {
        $unrelatedCookie = $this->cookie();
        $rememberRecords = $this->records;
        $context = $this->manager->create(['claire' => [Auth::USERID => 'embed', Auth::AUTHENTICATED => true]]);
        $context->saveAndClose();
        $record = $context->record();
        $token = $this->jwt->issue($record->id, $record->absoluteExpiresAt, $record->verificationSecret);
        $response = $this->dispatch($this->request('/logout', $unrelatedCookie)->withHeader('Origin', 'https://host.test')
            ->withoutHeader('X-Claire-Remember')->withHeader('X-Claire-Auth', 'Bearer ' . $token), 'logout');
        self::assertSame(204, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertSame($rememberRecords, $this->records);
        self::assertNull($this->store->read('test', $record->id));
    }

    public function testLegacyRememberNamespaceCannotRestore(): void
    {
        self::assertSame('test:auth:remember:v2:id', RememberSession::rememberKey('test:', 'id'));
        $cookie = str_repeat('a', 64);
        $this->records['test:auth:remember:' . hash('sha256', $cookie)] = json_encode(['user_id' => 'user-1', 'expires' => time() + 60], JSON_THROW_ON_ERROR);
        self::assertSame(401, $this->dispatch($this->request('/auth/remember', $cookie), 'remember')->getStatusCode());
    }

    public function testFailedRevocationCannotReportSuccessfulLogout(): void
    {
        $redis = $this->createStub(RedisClient::class);
        $redis->method('del')->willReturn(false);
        $this->expectException(\Semhoun\SlimSession\Exception\StorageUnavailableException::class);
        new RememberSession($redis, new Settings(['redis' => ['prefix' => 'test:']]))->revoke(str_repeat('a', 64));
    }
}
