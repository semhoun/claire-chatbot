<?php

declare(strict_types=1);

namespace App\Services\Session;

use App\Entity\TelegramSession as TelegramSessionEntity;
use App\Repository\TelegramSessionRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Database-backed session for Telegram users.
 *
 * Each Telegram user has exactly one session stored in the database,
 *
 * identified by their telegram_id.
 */

final class TelegramSession implements SessionInterface
{
    private const string FLASH_KEY = '__flash';

    private ?TelegramSessionEntity $telegramSessionEntity = null;

    private ?string $telegramId = null;

    /**
     * @var array<string, mixed>
     */
    private array $storage = [];

    /** @var array<string, mixed> Defaults are never persisted as channel overrides. */
    private array $defaults = [];

    /**
     * @var array<string, mixed>|null
     */
    private ?array $originalStorage = null;

    private bool $loaded = false;

    private ?TelegramFlash $telegramFlash = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Load session data from database.
     */
    public function load(string $telegramId): void
    {
        $this->clear();
        $this->loaded = false;
        $this->telegramSessionEntity = null;
        $this->telegramId = $telegramId;

        $telegramSessionRepository = $this->getRepository();
        $this->telegramSessionEntity = $telegramSessionRepository->findOrCreateByTelegramId($this->telegramId);
        $this->entityManager->refresh($this->telegramSessionEntity);
        $this->storage = $this->telegramSessionEntity->getSessionData();
        $this->originalStorage = $this->storage;
        $this->loaded = true;

        // Initialize flash handler with storage reference
        $this->telegramFlash = new TelegramFlash($this->storage);
    }

    /**
     * Persist session data to database.
     */
    public function save(): void
    {
        $this->ensureLoaded();

        if (! $this->telegramSessionEntity instanceof \App\Entity\TelegramSession || ! $this->loaded) {
            return;
        }

        $storage = $this->getPersistedStorage();

        if ($storage !== $this->originalStorage) {
            $this->telegramSessionEntity->setSessionData($storage);
        }

        // User settings may have changed even when session data is unchanged.
        $this->entityManager->flush();
        $this->originalStorage = $storage;
    }

    public function flush(): void
    {
        $this->ensureLoaded();
        $this->save();
        $this->clear();
        $this->loaded = false;
        $this->telegramSessionEntity = null;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->ensureLoaded();

        return $this->storage[$key] ?? $this->defaults[$key] ?? $default;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        $this->ensureLoaded();

        // Return all data except flash messages
        $data = $this->storage;
        unset($data[self::FLASH_KEY]);
        return $data + $this->defaults;
    }

    /** @param array<string, mixed> $defaults */
    public function inherit(array $defaults): void
    {
        $this->ensureLoaded();
        $this->defaults = $defaults + $this->defaults;
    }

    public function set(string $key, mixed $value): void
    {
        $this->ensureLoaded();
        $this->storage[$key] = $value;
    }

    /** @param array<string, mixed> $values */
    public function setValues(array $values): void
    {
        $this->ensureLoaded();

        foreach ($values as $key => $value) {
            $this->storage[$key] = $value;
        }
    }

    public function has(string $key): bool
    {
        $this->ensureLoaded();
        return array_key_exists($key, $this->storage) || array_key_exists($key, $this->defaults);
    }

    public function delete(string $key): void
    {
        $this->ensureLoaded();

        unset($this->storage[$key]);
    }

    public function clear(): void
    {
        $this->storage = [];
        $this->defaults = [];
        $this->originalStorage = null;

        if ($this->telegramFlash instanceof \App\Services\Session\TelegramFlash) {
            $this->telegramFlash->clear();
        }
    }

    public function getFlash(): FlashInterface
    {
        $this->ensureLoaded();

        if (! $this->telegramFlash instanceof \App\Services\Session\TelegramFlash) {
            $this->telegramFlash = new TelegramFlash($this->storage);
        }

        return $this->telegramFlash;
    }

    public function ensureLoaded(): void
    {
        if (! $this->loaded) {
            throw new Exception\SessionException(
                'TelegramSession not loaded. Call load() first with a telegram_id.'
            );
        }
    }

    private function getRepository(): TelegramSessionRepository
    {
        $entityRepository = $this->entityManager->getRepository(TelegramSessionEntity::class);

        if (! $entityRepository instanceof TelegramSessionRepository) {
            throw new Exception\SessionException(
                'Expected TelegramSessionRepository but got ' . $entityRepository::class
            );
        }

        return $entityRepository;
    }

    /**
     * @return array<string, mixed>
     */
    private function getPersistedStorage(): array
    {
        $storage = $this->storage;

        if ($this->telegramFlash instanceof \App\Services\Session\TelegramFlash) {
            $flashData = $this->telegramFlash->toArray();

            if ($flashData !== []) {
                $storage[self::FLASH_KEY] = $flashData;
            } else {
                unset($storage[self::FLASH_KEY]);
            }
        }

        return $storage;
    }
}
