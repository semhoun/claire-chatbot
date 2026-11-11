<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\Auth;
use App\Services\JwtTokenService;
use App\Services\ResourceRequestScope;
use App\Services\ResourceSessionValidator;
use App\Services\Session\InMemorySession;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

final readonly class ResourceCapabilityMiddleware implements MiddlewareInterface
{
    public function __construct(private JwtTokenService $tokens, private ResourceSessionValidator $sessions)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $query = $request->getQueryParams();
        if (! array_key_exists('token', $query)) {
            return $handler->handle($request);
        }

        $token = $query['token'];
        $resource = is_string($token) ? ($this->tokens->parseFileToken($token)
            ?? $this->tokens->parseStreamToken($token) ?? $this->tokens->parseResourcesToken($token)) : null;
        if ($resource === null || $request->getHeaderLine('X-Claire-Auth') !== '') {
            return new Response(401)->withHeader('Cache-Control', 'no-store');
        }
        if (! ResourceRequestScope::matches($request, $resource)) {
            return new Response(403)->withHeader('Cache-Control', 'no-store');
        }
        if (! $this->sessions->validate($resource)) {
            return new Response(401)->withHeader('Cache-Control', 'no-store');
        }

        $session = new InMemorySession([Auth::USERID => $resource['userId'], Auth::AUTHENTICATED => true]);
        return $handler->handle($request->withAttribute('session', $session)
            ->withAttribute('auth_resource', $resource)->withAttribute('auth_expires_at', $resource['expiresAt']))
            ->withoutHeader('X-Claire-Token')->withoutHeader('X-Claire-Minitoken')
            ->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer');
    }
}
