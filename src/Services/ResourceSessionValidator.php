<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Session\InMemorySession;
use Psr\Clock\ClockInterface;
use Semhoun\SlimSession\Jwt\InvalidTokenException;
use Semhoun\SlimSession\Jwt\JwtService;
use Semhoun\SlimSession\SessionConfig;
use Semhoun\SlimSession\SessionId;
use Semhoun\SlimSession\Storage\SessionStore;

final readonly class ResourceSessionValidator
{
    public function __construct(
        private SessionStore $store,
        private SessionConfig $config,
        private JwtService $jwt,
        private RememberSession $remember,
        private ClockInterface $clock,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function header(string $header): ?array
    {
        if (! preg_match('/\ABearer ([A-Za-z0-9_.-]+)\z/D', $header, $matches)) {
            return null;
        }

        try {
            $token = $this->jwt->verify($matches[1]);
        } catch (InvalidTokenException) {
            return null;
        }

        $record = $this->store->read($this->config->namespace, $token->sessionId);
        if (! $record instanceof \Semhoun\SlimSession\SessionRecord || ! hash_equals($record->verificationSecret, $token->verificationSecret)) {
            return null;
        }

        $identity = ['authSessionId' => $record->id, 'userId' => $record->data['claire'][Auth::USERID] ?? null];
        if (! $this->validate($identity)) {
            return null;
        }

        return $identity + ['expiresAt' => $token->expiresAt]
            + array_intersect_key($record->data['claire'], array_flip([RememberSession::ID, RememberSession::EXPIRES]));
    }

    /**
     * Storage failures deliberately propagate: never authorize on a signature alone.
     *
     * @param array<string, mixed> $identity
     */
    public function validate(array $identity): bool
    {
        $id = $identity['authSessionId'] ?? null;
        if (! is_string($id) || ! SessionId::valid($id)) {
            return false;
        }

        $record = $this->store->read($this->config->namespace, $id);
        if (! $record instanceof \Semhoun\SlimSession\SessionRecord || $record->schemaVersion !== 2 || $record->isExpired($this->clock->now()->getTimestamp())
            || ($record->data['claire'][Auth::AUTHENTICATED] ?? null) !== true
            || ! is_string($identity['userId'] ?? null) || $identity['userId'] === '' || $identity['userId'] === '0'
            || ($record->data['claire'][Auth::USERID] ?? null) !== $identity['userId']) {
            return false;
        }

        return $this->remember->valid(new InMemorySession($record->data['claire']));
    }

    public function expiresAt(string $id): ?int
    {
        $record = $this->store->read($this->config->namespace, $id);
        if (! $record instanceof \Semhoun\SlimSession\SessionRecord) {
            return null;
        }
        $expires = min($record->idleExpiresAt, $record->absoluteExpiresAt);
        if (array_key_exists(RememberSession::ID, $record->data['claire'] ?? [])) {
            $rememberExpires = $record->data['claire'][RememberSession::EXPIRES] ?? null;
            if (! is_int($rememberExpires)) {
                return null;
            }
            $expires = min($expires, $rememberExpires);
        }
        return $expires;
    }
}
