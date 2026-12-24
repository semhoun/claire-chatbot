<?php

declare(strict_types=1);

namespace App\Services\Session;

use App\Services\Auth;
use Semhoun\SlimSession\SessionContext;
use Semhoun\SlimSession\SessionState;

final class HttpSession implements SessionManagerInterface
{
    /** @var array<string, mixed> */
    private array $values = [];

    private ArrayFlash $flash;

    public function __construct(private readonly SessionContext $context)
    {
        $this->flash = new ArrayFlash($this->assertWritable(...));
        if ($context->state() === SessionState::Open) {
            $this->values = $context->get('claire', []);
            $this->flash->fromArray($context->consumeFlash('claire', []));
        }
    }

    public function context(): SessionContext
    {
        return $this->context;
    }

    public function getId(): string
    {
        return $this->context->record()?->id ?? '';
    }

    public function getStorageAsArray(): array
    {
        return $this->values;
    }

    public function all(): array
    {
        return $this->values;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->has($key) ? $this->values[$key] : $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->setValues([$key => $value]);
    }

    public function setValues(array $values): void
    {
        $this->assertWritable();
        $this->values = array_replace($this->values, $values);
    }

    public function delete(string $key): void
    {
        $this->assertWritable();
        unset($this->values[$key]);
    }

    public function clear(): void
    {
        $this->assertWritable();
        $this->values = [];
        $this->flash->clear();
    }

    public function getFlash(): FlashInterface
    {
        $this->assertWritable();
        return $this->flash;
    }

    public function create(?int $absoluteExpiresAt = null): void
    {
        $this->assertWritable();
        $this->context->startNew(absoluteExpiresAt: $absoluteExpiresAt);
        $this->values = [];
        $this->flash = new ArrayFlash($this->assertWritable(...));
    }

    public function expiresAt(): ?int
    {
        $record = $this->context->record();
        return $record instanceof \Semhoun\SlimSession\SessionRecord ? min($record->idleExpiresAt, $record->absoluteExpiresAt) : null;
    }

    // Outside 'claire': never loaded from preferences or copied to job snapshots.
    public function grantAdmin(string $subject, int $expiresAt): void
    {
        $this->context->set('oidc_admin', ['sub' => $subject, 'expires' => $expiresAt]);
    }

    public function adminExpiresAt(): ?int
    {
        if ($this->context->state() !== SessionState::Open || $this->get(Auth::AUTHENTICATED) !== true) {
            return null;
        }

        $grant = $this->context->get('oidc_admin');
        return is_string($grant['sub'] ?? null) && $grant['sub'] !== ''
            && $grant['sub'] === $this->get(Auth::USERID) && is_int($grant['expires'] ?? null)
            ? $grant['expires'] : null;
    }

    public function saveAndClose(): void
    {
        if ($this->context->state() === SessionState::Open) {
            $this->context->set('claire', $this->values);
            $this->context->flash('claire', $this->flash->toArray());
            $this->context->saveAndClose();
        }
    }

    public function destroy(): void
    {
        $this->assertWritable();
        if ($this->context->state() === SessionState::Open) {
            $this->context->destroy();
        }
        $this->values = [];
        $this->flash = new ArrayFlash($this->assertWritable(...));
    }

    private function assertWritable(): void
    {
        if (! in_array($this->context->state(), [SessionState::Open, SessionState::Absent], true)) {
            throw new \LogicException('Session is closed.');
        }
    }
}
