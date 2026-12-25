<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\TelegramSessionRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Table(name: 'telegram_session')]
#[ORM\Index(name: 'idx_session_brain', columns: ['brain_avatar'])]
#[ORM\Index(name: 'idx_session_workflow', columns: ['comfyui_workflow'])]

#[ORM\UniqueConstraint(name: 'uk_telegram_id', columns: ['telegram_id'])]

#[ORM\Index(name: 'idx_telegram_id', columns: ['telegram_id'])]

#[ORM\Entity(repositoryClass: TelegramSessionRepository::class)]

#[ORM\HasLifecycleCallbacks]

class TelegramSession
{
    use PreferenceFields;

    #[ORM\Id]

    #[ORM\Column(name: 'id', type: 'bigint', nullable: false)]

    #[ORM\GeneratedValue(strategy: 'AUTO')]

    private ?string $id = null;

    #[ORM\Column(name: 'telegram_id', type: 'string', length: 64, unique: true, nullable: false)]

    private string $telegramId;

    #[ORM\Column(name: 'user_id', type: 'string', length: 64, nullable: true)]
    private ?string $userId = null;

    #[ORM\Column(name: 'logged', type: 'boolean', nullable: true)]
    private ?bool $logged = null;

    #[ORM\Column(name: 'thread_id', type: 'string', nullable: true)]
    private ?string $threadId = null;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable', nullable: false)]

    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable', nullable: false)]

    private \DateTimeImmutable $updatedAt;

    #[ORM\PrePersist]

    public function onPrePersist(): void
    {
        $now = new \DateTimeImmutable('now');

        $this->createdAt ??= $now;

        $this->updatedAt = $now;
    }

    #[ORM\PreUpdate]

    public function onPreUpdate(): void
    {
        $this->updatedAt = new \DateTimeImmutable('now');
    }

    public function getId(): ?string
    {
        return $this->id;
    }

    public function getTelegramId(): string
    {
        return $this->telegramId;
    }

    public function setTelegramId(string $telegramId): void
    {
        $this->telegramId = $telegramId;
    }

    /**
     * @return array<string, mixed>
     */

    public function getSessionData(): array
    {
        return array_filter([
            'user_id' => $this->userId, 'logged' => $this->logged, 'threadId' => $this->threadId,
        ], static fn (mixed $value): bool => $value !== null) + $this->values();
    }

    /**
     * @param array<string, mixed> $sessionData
     */

    public function setSessionData(array $sessionData): void
    {
        $this->userId = $sessionData['user_id'] ?? null;
        $this->logged = $sessionData['logged'] ?? null;
        $this->threadId = $sessionData['threadId'] ?? null;
        unset($sessionData['user_id'], $sessionData['logged'], $sessionData['threadId'], $sessionData['telegram_id']);
        $this->replace($sessionData);
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): void
    {
        $this->createdAt = $createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTimeImmutable $updatedAt): void
    {
        $this->updatedAt = $updatedAt;
    }
}
