<?php

declare(strict_types=1);

namespace App\Test\Unit\Middleware;

use App\Middleware\HttpSessionMiddleware;
use App\Services\RememberSession;
use App\Services\RedisClient;
use App\Services\Settings;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Semhoun\SlimSession\Clock\SystemClock;
use Semhoun\SlimSession\Exception\StorageUnavailableException;
use Semhoun\SlimSession\Exception\WriteConflictException;
use Semhoun\SlimSession\Http\HttpConfig;
use Semhoun\SlimSession\Http\SessionGuard;
use Semhoun\SlimSession\Http\SessionMiddleware;
use Semhoun\SlimSession\Jwt\JwtService;
use Semhoun\SlimSession\SessionConfig;
use Semhoun\SlimSession\SessionManager;
use Semhoun\SlimSession\Storage\InMemorySessionStore;
use Semhoun\SlimSession\Storage\SessionStore;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class HttpSessionSecurityTest extends TestCase
{
    public function testLibraryFinalizesBoundedCreationAndSuppliesAdmissionExpiry(): void
    {
        $clock = new SystemClock();
        $store = new InMemorySessionStore($clock);
        $tokens = $this->tokens($clock);
        $adapter = new HttpSessionMiddleware(
            new RememberSession($this->createStub(RedisClient::class), new Settings([])));
        $deadline = time() + 30;
        $context = null;
        $business = $this->createStub(RequestHandlerInterface::class);
        $business->method('handle')->willReturnCallback(
            static function ($request) use ($deadline, &$context): Response {
                $context = SessionGuard::context($request);
                self::assertNull($request->getAttribute(HttpSessionMiddleware::AUTH_EXPIRES_AT));
                $session = $request->getAttribute('session');
                $session->create($deadline);
                self::assertSame($context, $session->context());
                $session->set('logged', true);
                return new Response(204);
            }
        );
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturnCallback(fn ($request) => $adapter->process($request, $business));
        $request = new ServerRequestFactory()->createServerRequest('POST', 'https://claire.test/auth/remember');
        $response = $this->library($store, $clock, $tokens)->process($request, $handler);
        self::assertSame(204, $response->getStatusCode());
        self::assertSame(\Semhoun\SlimSession\SessionState::Closed, $context->state());
        $credential = $response->getHeaderLine('X-Claire-Token');
        $reference = $tokens->verify($credential);
        self::assertSame($context->record()->id, $reference->sessionId);
        self::assertSame($deadline, $reference->expiresAt);
        self::assertSame((string) $deadline, $response->getHeaderLine('X-Session-Absolute-Expires-At'));
        self::assertTrue($store->read('test', $reference->sessionId)->data['claire']['logged']);

        $authenticated = $this->createStub(RequestHandlerInterface::class);
        $authenticated->method('handle')->willReturnCallback(static function ($request) use ($reference): Response {
            self::assertSame($reference->expiresAt, SessionGuard::admission($request)->expiresAt);
            self::assertSame($reference->expiresAt, $request->getAttribute(HttpSessionMiddleware::AUTH_EXPIRES_AT));
            return new Response(204);
        });
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturnCallback(fn ($request) => $adapter->process(
            $request->withHeader('X-Claire-Auth', 'not reparsed by adapter'), $authenticated));
        $response = $this->library($store, $clock, $tokens)->process(
            $request->withHeader('X-Claire-Auth', 'Bearer ' . $credential), $handler);
        self::assertSame(204, $response->getStatusCode());
    }

    public function testConfiguredDiStackResolvesRoutingBeforeAuthAndReturnsAnonymousStatus(): void
    {
        $clock = new SystemClock();
        $settings = new Settings([
            'debug' => false, 'name' => 'Claire',
            'security' => require dirname(__DIR__, 3) . '/config/settings/security.php',
            'session' => [
                'namespace' => 'stack-test', 'idle_lifetime' => 86400, 'absolute_lifetime' => 604800,
                'issuer' => 'claire-session-v2', 'audience' => 'claire-http-session-v2',
                'canonical_origin' => 'https://claire.test', 'lifetime' => 86400,
                'refresh_before_expire' => 3600, 'jwt' => ['secret' => str_repeat('s', 32)],
            ],
        ]);
        $builder = new \DI\ContainerBuilder();
        $builder->addDefinitions(dirname(__DIR__, 3) . '/config/dependencies.php');
        $builder->addDefinitions([
            Settings::class => $settings,
            \Doctrine\DBAL\Connection::class => \Doctrine\DBAL\DriverManager::getConnection([
                'driver' => 'pdo_sqlite', 'memory' => true,
            ]),
            ClockInterface::class => $clock,
            SessionStore::class => new InMemorySessionStore($clock),
            RedisClient::class => $this->createStub(RedisClient::class),
            \App\Services\Auth::class => $this->createStub(\App\Services\Auth::class),
            \Psr\Log\LoggerInterface::class => new \Psr\Log\NullLogger(),
        ]);
        $app = \DI\Bridge\Slim\Bridge::create($builder->build());
        $app->addBodyParsingMiddleware();
        (require dirname(__DIR__, 3) . '/config/middleware.php')($app);
        (require dirname(__DIR__, 3) . '/config/routes/base.php')($app);
        (require dirname(__DIR__, 3) . '/config/routes/admin.php')($app);
        $app->get('/private', static fn ($request, $response) => $response->withStatus(204))->setName('private');
        $app->get('/auth/status', static fn ($request, $response) => $response
            ->withHeader(SessionMiddleware::METADATA_RESPONSE, '1'));
        $request = new ServerRequestFactory()->createServerRequest('GET', 'https://claire.test/private');
        self::assertSame(401, $app->handle($request)->getStatusCode());
        $response = $app->handle($request->withUri(new \Slim\Psr7\Uri('https', 'claire.test', null, '/auth/status')));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(false, json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['authenticated']);
        self::assertFalse($response->hasHeader('X-Claire-Token'));
        $avatar = new ServerRequestFactory()->createServerRequest('GET', 'https://claire.test/avatars/invalid')
            ->withHeader('X-Claire-Auth', 'Bearer invalid');
        $response = $app->handle($avatar);
        self::assertSame(404, $response->getStatusCode());
        self::assertContains('no-store', explode(', ', $response->getHeaderLine('Cache-Control')));
        self::assertFalse($response->hasHeader('X-Claire-Token'));
        $private = $avatar->withUri(new \Slim\Psr7\Uri('https', 'claire.test', null, '/admin/avatars/invalid'));
        self::assertSame(401, $app->handle($private)->getStatusCode());
    }

    private function library(SessionStore $store, ClockInterface $clock, JwtService $jwt): SessionMiddleware
    {
        return new SessionMiddleware(new SessionManager($store, new SessionConfig('test'), $clock), $jwt,
            new HttpConfig('header', 'https://claire.test', credentialHeader: 'X-Claire-Auth',
                responseTokenHeader: 'X-Claire-Token'), $clock, new ResponseFactory());
    }

    private function tokens(ClockInterface $clock, string $audience = 'http'): JwtService
    {
        return new JwtService($clock, 'claire', $audience, ['test' => str_repeat('s', 32)], 'test');
    }

    #[TestWith(['bare'])]
    #[TestWith(['wrong-secret'])]
    #[TestWith(['wrong-audience'])]
    #[TestWith(['missing-record'])]
    #[TestWith(['revoked'])]
    public function testInvalidCredentialCannotReachBusinessHandler(string $case): void
    {
        $clock = new SystemClock();
        $store = new InMemorySessionStore($clock);
        $manager = new SessionManager($store, new SessionConfig('test'), $clock);
        $context = $manager->create();
        $context->saveAndClose();
        $record = $context->record();
        $tokens = $this->tokens($clock);
        $issuer = $case === 'wrong-audience' ? $this->tokens($clock, 'resource') : $tokens;
        $token = $issuer->issue($record->id, $record->absoluteExpiresAt,
            $case === 'wrong-secret' ? str_repeat('a', 64) : $record->verificationSecret);
        if ($case === 'revoked') {
            $manager->load($record->id)->destroy();
        }
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::never())->method('handle');
        $request = new ServerRequestFactory()->createServerRequest('GET', 'https://claire.test/private')
            ->withHeader('X-Claire-Auth', $case === 'bare' ? $token : 'Bearer ' . $token);
        $response = $this->library($case === 'missing-record' ? new InMemorySessionStore($clock) : $store,
            $clock, $tokens)->process($request, $handler);
        self::assertSame(401, $response->getStatusCode());
        self::assertFalse($response->hasHeader('X-Claire-Token'));
    }

    #[TestWith([503])]
    #[TestWith([409])]
    public function testFailedSaveEmitsNoCredentialOrBusinessSuccess(int $expectedStatus): void
    {
        $clock = new SystemClock();
        $real = new InMemorySessionStore($clock);
        $store = $this->createStub(SessionStore::class);
        $store->method('acquire')->willReturnCallback($real->acquire(...));
        $store->method('create')->willReturnCallback($real->create(...));
        $store->method('release')->willReturnCallback($real->release(...));
        $store->method('save')->willThrowException($expectedStatus === 503
            ? new StorageUnavailableException('offline') : new WriteConflictException('lease expired'));
        $tokens = $this->tokens($clock);
        $adapter = new HttpSessionMiddleware(
            new RememberSession($this->createStub(RedisClient::class), new Settings([])));
        $business = $this->createStub(RequestHandlerInterface::class);
        $business->method('handle')->willReturnCallback(static function ($request): Response {
            $session = $request->getAttribute('session');
            $session->create(time() + 30);
            $session->setValues(['logged' => true, 'user_id' => 'u']);
            return new Response(204);
        });
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturnCallback(fn ($request) => $adapter->process($request, $business));
        $response = $this->library($store, $clock, $tokens)->process(
            new ServerRequestFactory()->createServerRequest('POST', 'https://claire.test/auth/remember'), $handler);
        self::assertSame($expectedStatus, $response->getStatusCode());
        self::assertFalse($response->hasHeader('X-Claire-Token'));
    }
}
