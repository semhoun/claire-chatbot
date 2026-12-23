<?php

declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\App;

final readonly class PingMiddleware implements MiddlewareInterface
{
    public function __construct(private App $app)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->getMethod() !== 'GET'
            || $request->getUri()->getPath() !== rtrim($this->app->getBasePath(), '/') . '/ping'
        ) {
            return $handler->handle($request);
        }

        $response = $this->app->getResponseFactory()->createResponse();
        $response->getBody()->write('pong');

        return $response->withHeader('Content-Type', 'text/plain')
            ->withHeader('Cache-Control', 'no-store');
    }
}
