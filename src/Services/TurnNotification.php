<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;

final class TurnNotification
{
    // Keep this order stable: each position in notification_types describes one identifier.
    public const array COLUMNS = [
        'botId' => 'notification_bot_id',
        'updateId' => 'notification_update_id',
        'chatId' => 'notification_chat_id',
        'messageThreadId' => 'notification_thread_id',
        'replyToMessageId' => 'notification_reply_to_id',
        'messageId' => 'notification_message_id',
        'sessionId' => 'notification_session_id',
    ];

    /** @return array<string, string|null> */
    public static function columns(array $notification): array
    {
        if (array_diff_key($notification, self::COLUMNS) !== []) {
            throw new InvalidArgumentException('Invalid chat turn notification context');
        }

        $columns = [];
        $types = '';
        foreach (self::COLUMNS as $key => $column) {
            $value = $notification[$key] ?? null;
            $types .= match (true) {
                ! array_key_exists($key, $notification) => '-',
                $value === null => 'n',
                is_int($value) => 'i',
                is_string($value) => 's',
                default => throw new InvalidArgumentException('Invalid chat turn notification context'),
            };
            $columns[$column] = $value === null ? null : (string) $value;
        }

        return $columns + ['notification_types' => $types];
    }

    /** @return array<string, string|int|null> */
    public static function fromRow(array $row): array
    {
        $notification = [];
        $index = 0;
        foreach (self::COLUMNS as $key => $column) {
            $type = $row['notification_types'][$index];
            ++$index;
            if ($type !== '-') {
                $notification[$key] = match ($type) {
                    'n' => null,
                    'i' => (int) $row[$column],
                    's' => $row[$column],
                };
            }
        }

        return $notification;
    }
}
