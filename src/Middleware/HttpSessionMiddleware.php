<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\RememberSession;
use App\Services\Session\HttpSession;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Semhoun\SlimSession\Http\SessionGuard;

/** Claire business adapter. Credential verification and leases belong to slim-session. */
final readonly class HttpSessionMiddleware implements MiddlewareInterface
{
    public const string SESSION_ATTRIBUTE = 'session';
    public const string AUTH_EXPIRES_AT = 'auth_expires_at';
    public const string AUTH_RESOURCE = 'auth_resource';

    public function __construct(
        private RememberSession $rememberSession,
    ) {
    }

    public function process(Request $request, Handler $handler): Response
    {
        if ($request->getAttribute(self::AUTH_RESOURCE) !== null) {
            return $handler->handle($request);
        }
        $session = new HttpSession(SessionGuard::context($request));
        if (! $this->rememberSession->valid($session)) {
            throw new \Semhoun\SlimSession\Http\HttpSessionException(401, 'Remember session revoked.');
        }
        $response = $handler->handle($request->withAttribute(self::SESSION_ATTRIBUTE, $session)
            ->withAttribute(self::AUTH_EXPIRES_AT, SessionGuard::admission($request)?->expiresAt));
        $session->saveAndClose();

        return $response;
    }
}
