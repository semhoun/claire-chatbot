<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\Auth;
use App\Services\Session\HttpSession;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Response as SlimResponse;

final readonly class AdminMiddleware implements MiddlewareInterface
{
    public function process(Request $request, Handler $handler): Response
    {
        $session = $request->getAttribute(HttpSessionMiddleware::SESSION_ATTRIBUTE);
        $now = time();
        if (! $session instanceof HttpSession || $session->get(Auth::AUTHENTICATED) !== true
            || $request->getAttribute(HttpSessionMiddleware::AUTH_RESOURCE) !== null
            || ($session->expiresAt() ?? 0) <= $now) {
            $response = new SlimResponse(401);
            $response->getBody()->write('{"error":"unauthorized"}');
        } elseif (($session->adminExpiresAt() ?? 0) <= $now) {
            $response = new SlimResponse(403);
            $response->getBody()->write('{"error":"forbidden"}');
        } else {
            return $handler->handle($request)->withHeader('Cache-Control', 'no-store');
        }

        return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
    }
}
