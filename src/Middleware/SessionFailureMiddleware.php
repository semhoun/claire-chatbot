<?php

declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Semhoun\SlimSession\Exception\StorageUnavailableException;
use Slim\Psr7\Response;

/** Includes lazy DI/Redis connection failures before the library middleware starts. */
final readonly class SessionFailureMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (\RedisException|StorageUnavailableException) {
            return new Response(503)->withHeader('Cache-Control', 'no-store');
        }
    }
}
