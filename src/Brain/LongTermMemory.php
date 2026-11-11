<?php

declare(strict_types=1);

namespace App\Brain;

use App\Services\Auth;
use App\Services\Session\SessionInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;

final readonly class LongTermMemory
{
    public const string SESSION_KEY = 'long_term_memory_enabled';

    public function __construct(
        private Connection $connection,
        private SessionInterface $session,
        private int $maxCharacters = 4000,
        private int $updateEveryUserMessages = 5,
    ) {
    }

    public function shouldEvolve(int $userMessageCount): bool
    {
        return $this->session->get(self::SESSION_KEY, false) === true
            && $userMessageCount > 0
            && $userMessageCount % max(1, $this->updateEveryUserMessages) === 0;
    }

    public function recall(): string
    {
        return mb_substr($this->snapshot(), 0, max(0, $this->maxCharacters));
    }

    /** Untruncated content for exact optimistic-write comparisons. */
    public function snapshot(): string
    {
        if ($this->session->get(self::SESSION_KEY, false) !== true) {
            return '';
        }

        $userId = (string) $this->session->get(Auth::USERID, '');
        if ($userId === '') {
            return '';
        }

        $memory = $this->connection->fetchOne(
            'SELECT content FROM long_term_memory WHERE user_id = :user_id',
            ['user_id' => $userId]
        );

        return is_string($memory) ? $memory : '';
    }

    public function store(string $content, ?string $expectedContent = null): void
    {
        if ($this->session->get(self::SESSION_KEY, false) !== true) {
            return;
        }

        $userId = (string) $this->session->get(Auth::USERID, '');
        $content = trim(mb_substr($content, 0, max(0, $this->maxCharacters)));
        if ($userId === '' || $content === '') {
            return;
        }

        if ($content === $expectedContent) {
            return;
        }

        $where = 'user_id = :user_id';
        $values = [
            'content' => $content,
            'updated_at' => new \DateTimeImmutable(),
            'user_id' => $userId,
        ];
        if ($expectedContent !== null) {
            $where .= $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform
                ? ' AND CAST(content AS BINARY) = CAST(:expected AS BINARY)' : ' AND content = :expected';
            $values['expected'] = $expectedContent;
        }
        $updated = $this->connection->executeStatement(
            'UPDATE long_term_memory SET content = :content, updated_at = :updated_at WHERE ' . $where,
            $values,
            ['updated_at' => 'datetime_immutable'],
        );

        if ($updated === 0) {
            if ($expectedContent !== null && $expectedContent !== '') {
                throw new \RuntimeException('Long-term memory changed; refusing stale update');
            }
            if ($expectedContent === null && $this->connection->fetchOne(
                'SELECT content FROM long_term_memory WHERE user_id = ?', [$userId]
            ) !== false) {
                return;
            }
            try {
                $this->connection->insert('long_term_memory', [
                    'user_id' => $userId,
                    'content' => $content,
                    'updated_at' => new \DateTimeImmutable(),
                ], ['updated_at' => 'datetime_immutable']);
            } catch (UniqueConstraintViolationException $exception) {
                throw new \RuntimeException('Long-term memory changed; refusing stale update', 0, $exception);
            }
        }
    }

    public function replace(string $content, ?string $expectedContent = null): void
    {
        $userId = (string) $this->session->get(Auth::USERID, '');
        if ($userId === '') {
            return;
        }

        if ($expectedContent !== null) {
            if (trim(mb_substr($content, 0, max(0, $this->maxCharacters))) !== '') {
                $this->store($content, $expectedContent);
                return;
            }
            if ($this->session->get(self::SESSION_KEY, false) !== true) {
                return;
            }
            $condition = $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform
                ? 'CAST(content AS BINARY) = CAST(:expected AS BINARY)' : 'content = :expected';
            $deleted = $this->connection->executeStatement(
                'DELETE FROM long_term_memory WHERE user_id = :user_id AND ' . $condition,
                ['user_id' => $userId, 'expected' => $expectedContent],
            );
            if ($deleted === 0 && ($expectedContent !== '' || $this->connection->fetchOne(
                'SELECT content FROM long_term_memory WHERE user_id = ?', [$userId]
            ) !== false)) {
                throw new \RuntimeException('Long-term memory changed; refusing stale replacement');
            }
            return;
        }

        $this->connection->transactional(function () use ($userId, $content): void {
            $this->connection->delete('long_term_memory', ['user_id' => $userId]);
            $this->store($content);
        });
    }
}
