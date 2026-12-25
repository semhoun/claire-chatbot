<?php

declare(strict_types=1);

namespace App\Test\Support;

require_once __DIR__ . '/../Support/StorageMigrationFixtures.php';

use Doctrine\DBAL\Connection;
use Migrations\Version20260917000000;

final class ChatTurnSqlSchema
{
    public static function history(\PDO $pdo, bool $temporary = false, bool $revision = true): void
    {
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $id = match ($driver) {
            'mysql' => 'BIGINT AUTO_INCREMENT PRIMARY KEY',
            'pgsql' => 'BIGSERIAL PRIMARY KEY',
            default => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        };
        $pdo->exec('CREATE ' . ($temporary ? 'TEMPORARY ' : '') . 'TABLE IF NOT EXISTS chat_history ('
            . "id $id, user_id VARCHAR(255) NOT NULL, thread_id VARCHAR(128) UNIQUE NOT NULL,"
            . ' display_messages_count INTEGER DEFAULT 0, title TEXT, summary TEXT,'
            . ($revision ? ' revision BIGINT DEFAULT 0, current_turn_id VARCHAR(128),' : '')
            . ' created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP'
            . ($driver === 'mysql' ? ' ON UPDATE CURRENT_TIMESTAMP' : '') . ')');
        self::messages($pdo, $temporary);
    }

    public static function messages(\PDO $pdo, bool $temporary = false): void
    {
        $pdo->exec('CREATE ' . ($temporary ? 'TEMPORARY ' : '') . 'TABLE chat_message ('
            . 'history_id BIGINT NOT NULL, projection VARCHAR(8) NOT NULL, ordinal INTEGER NOT NULL,'
            . ' message_id VARCHAR(255) NOT NULL, message_role VARCHAR(32) NOT NULL, archived INTEGER NOT NULL,'
            . ' payload TEXT NOT NULL, PRIMARY KEY(history_id, projection, ordinal)'
            . ($temporary ? '' : ', FOREIGN KEY(history_id) REFERENCES chat_history(id) ON DELETE CASCADE') . ')');
    }

    public static function snapshot(Connection|\PDO $db, ?string $thread = null): array
    {
        $pdo = $db instanceof Connection ? $db->getNativeConnection() : $db;
        $stmt = $pdo->prepare('SELECT id FROM chat_history' . ($thread === null ? '' : ' WHERE thread_id = ?'));
        $stmt->execute($thread === null ? [] : [$thread]);
        $store = new \App\Brain\ChatHistory\ChatMessageRows($pdo);
        return $store::checkpoint($store->read((int) $stmt->fetchColumn()));
    }

    public static function append(Connection $db, string $text): void
    {
        $row = $db->fetchAssociative('SELECT user_id, thread_id FROM chat_history');
        $session = new \App\Services\Session\InMemorySession([\App\Services\Auth::USERID => $row['user_id']]);
        new \App\Brain\ChatHistory\UserChatHistory($session, $db->getNativeConnection(), threadId: $row['thread_id'])
            ->addMessage(new \NeuronAI\Chat\Messages\UserMessage($text));
    }

    public static function seed(\PDO $pdo, string $owner, string $thread, string $active, string $display): void
    {
        $pdo->prepare('INSERT OR IGNORE INTO chat_history (user_id, thread_id) VALUES (?, ?)')
            ->execute([$owner, $thread]);
        $pdo->prepare('UPDATE chat_history SET display_messages_count = ? WHERE thread_id = ?')
            ->execute([count(json_decode($display, true, flags: JSON_THROW_ON_ERROR)), $thread]);
        $id = (int) $pdo->query('SELECT id FROM chat_history')->fetchColumn();
        $store = new \App\Brain\ChatHistory\ChatMessageRows($pdo);
        $store->write($id, $store->read($id), $store::restore([
            'user_id' => $owner, 'thread_id' => $thread, 'messages' => $active, 'display_messages' => $display,
        ]));
    }

    public static function create(Connection $connection, bool $temporary = false): void
    {
        self::history($connection->getNativeConnection(), $temporary, false);
        require_once __DIR__ . '/TelegramSqlSchema.php';
        $migration = new Version20260917000000($connection, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) {
            $sql = $query->getStatement();
            if ($temporary) {
                $sql = str_replace('CREATE TABLE ', 'CREATE TEMPORARY TABLE ', $sql);
            }
            $connection->executeStatement($sql, $query->getParameters(), $query->getTypes());
        }
        self::notifications($connection);
    }

    public static function notifications(Connection $connection): void
    {
        foreach ([\App\Test\Support\BackfillNotifications::class, \App\Test\Support\VerifyNotifications::class] as $class) {
            $migration = new $class($connection, new \Psr\Log\NullLogger());
            $migration->up(new \Doctrine\DBAL\Schema\Schema());
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
        }
    }
}
