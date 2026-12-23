<?php

declare(strict_types=1);

namespace App\Test\Unit\Middleware;

use App\Middleware\SessionFailureMiddleware;
use App\Services\Settings;
use DI\Container;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\MiddlewareInterface;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class PingMiddlewareTest extends TestCase
{
    #[TestWith([''])]
    #[TestWith(['/chat'])]
    public function testAnonymousPingBeforeSessions(string $basePath): void
    {
        $sessions = $this->createMock(MiddlewareInterface::class);
        $sessions->expects(self::never())->method('process');
        $app = $this->createApp($basePath, $sessions);
        $request = new ServerRequestFactory()->createServerRequest('GET', $basePath . '/ping');

        $response = $app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('pong', (string) $response->getBody());
        self::assertSame('text/plain', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertFalse($response->hasHeader('X-Claire-Token'));
    }

    #[TestWith(['', 'POST', '/ping'])]
    #[TestWith(['/chat', 'HEAD', '/chat/ping'])]
    #[TestWith(['', 'GET', '/ping/'])]
    #[TestWith(['/chat', 'GET', '/chat/ping/private'])]
    #[TestWith(['/chat', 'GET', '/ping'])]
    #[TestWith(['', 'GET', '/chat/ping'])]
    #[TestWith(['', 'GET', '/health'])]
    public function testOtherRequestsReachSessions(string $basePath, string $method, string $path): void
    {
        $sessions = $this->createMock(MiddlewareInterface::class);
        $sessions->expects(self::once())->method('process')->willReturn(new Response(204));
        $app = $this->createApp($basePath, $sessions);
        $request = new ServerRequestFactory()->createServerRequest($method, $path);

        self::assertSame(204, $app->handle($request)->getStatusCode());
    }

    private function createApp(string $basePath, MiddlewareInterface $sessions): App
    {
        $container = new Container();
        $container->set(Settings::class, new Settings([
            'debug' => false,
            'security' => ['cors' => ['allowed_origins' => []]],
        ]));
        $container->set(SessionFailureMiddleware::class, $sessions);
        $app = AppFactory::create(container: $container);
        $container->set(App::class, $app);
        $app->setBasePath($basePath);
        $middleware = require dirname(__DIR__, 3) . '/config/middleware.php';
        $middleware($app);

        return $app;
    }
}
