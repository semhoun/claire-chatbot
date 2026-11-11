<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Session\InMemorySession;
use App\Services\Session\SessionInterface;
use Doctrine\ORM\EntityManagerInterface;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpUnauthorizedException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Routing\RouteContext;

final readonly class SseAccess
{
    public function __construct(
        private JwtTokenService $jwtTokenService,
        private EntityManagerInterface $entityManager,
        private ChatGenerationState $chatGenerationState,
        private Settings $settings,
        private ResourceSessionValidator $sessions,
    ) {
    }

    /** @param array<string, mixed> $input */
    public function authenticate(array $input): InMemorySession
    {
        $basePath = rtrim((string) parse_url((string) $this->settings->get('base_url'), PHP_URL_PATH), '/');
        $path = $basePath . '/brain/stream';
        $request = new ServerRequestFactory()->createServerRequest('GET', $path)
            ->withAttribute(RouteContext::BASE_PATH, $basePath);
        if (count($input) !== 6 || ($input['method'] ?? null) !== 'GET' || ($input['path'] ?? null) !== $path
            || ! in_array($input['credentialType'] ?? null, ['header', 'capability'], true)
            || ! is_string($input['credential'] ?? null) || $input['credential'] === ''
            || ! $this->jwtTokenService->validResources([
                [
                    'type' => 'stream',
                    'threadId' => $input['threadId'] ?? null,
                    'sessionId' => $input['sessionId'] ?? null,
                ],
            ])) {
            throw new HttpBadRequestException($request);
        }

        $request = $request->withQueryParams(['threadId' => $input['threadId'], 'sessionId' => $input['sessionId']]);
        $credential = $input['credential'];
        $resource = $input['credentialType'] === 'capability' ? ($this->jwtTokenService->parseStreamToken($credential)
            ?? $this->jwtTokenService->parseResourcesToken($credential)
            ?? $this->jwtTokenService->parseFileToken($credential)) : null;
        $arraySession = new InMemorySession([]);
        if ($resource !== null) {
            if (! ResourceRequestScope::matches($request, $resource)) {
                throw new HttpForbiddenException($request);
            }

            $arraySession->set(Auth::USERID, $resource['userId']);
            $arraySession->set(Auth::AUTHENTICATED, true);
            $arraySession->set('authSessionId', $resource['authSessionId']);
            if (array_key_exists(RememberSession::ID, $resource)) {
                $arraySession->set(RememberSession::ID, $resource[RememberSession::ID]);
                $arraySession->set(RememberSession::EXPIRES, $resource[RememberSession::EXPIRES] ?? null);
            }
        } else {
            $parsed = $input['credentialType'] === 'header' ? $this->sessions->header($credential) : null;
            if ($parsed === null) {
                throw new HttpUnauthorizedException($request);
            }

            $arraySession->set(Auth::USERID, $parsed['userId']);
            $arraySession->set(Auth::AUTHENTICATED, true);
            $arraySession->set('authSessionId', $parsed['authSessionId']);
            foreach ([RememberSession::ID, RememberSession::EXPIRES] as $key) {
                if (array_key_exists($key, $parsed)) {
                    $arraySession->set($key, $parsed[$key]);
                }
            }
        }

        $this->check($arraySession, $input['threadId']);
        $expires = $this->sessions->expiresAt($arraySession->get('authSessionId'));
        if ($expires === null || $expires <= time()) {
            throw new HttpUnauthorizedException($request);
        }
        $arraySession->set('authSessionExpiresAt', $expires);
        return $arraySession;
    }

    public function check(SessionInterface $session, string $threadId): void
    {
        $serverRequest = new ServerRequestFactory()->createServerRequest('POST', '/snapshot');
        $userId = $session->get(Auth::USERID);
        if (! is_string($userId) || $userId === '' || $userId === '0'
            || $session->get(Auth::AUTHENTICATED) !== true || ! $this->sessions->validate([
                'userId' => $userId, 'authSessionId' => $session->get('authSessionId'),
            ])) {
            throw new HttpUnauthorizedException($serverRequest);
        }

        // Recheck both facts in one fresh SQL statement, never Doctrine's managed identity map.
        $access = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT h.user_id FROM account a LEFT JOIN chat_history h ON h.thread_id = ? WHERE a.id = ?',
            [$threadId, $userId],
        );
        if ($access === false) {
            throw new HttpUnauthorizedException($serverRequest);
        }

        if ($access['user_id'] !== null) {
            if ($access['user_id'] !== $userId) {
                throw new HttpForbiddenException($serverRequest);
            }

            return;
        }

        $state = $this->chatGenerationState->get($userId, $threadId);
        if (($state['messageId'] ?? '') === ''
            || ! in_array($state['status'] ?? '', ['queued', 'running', 'done', 'stopped', 'error'], true)) {
            throw new HttpForbiddenException($serverRequest);
        }
    }
}
