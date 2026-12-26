<?php

declare(strict_types=1);

namespace App\Brain\ChatHistory;

use NeuronAI\Chat\Messages\Message;

final class StoredMessageProjection
{
    /**
     * @param array<string, array{message: Message, archived: bool}> $stored
     * @param list<Message> $active
     * @param array<Message> $display
     *
     * @return array<string, array{message: Message, archived: bool}>
     */
    public static function synchronize(array $stored, array $active, array $display): array
    {
        $initial = $stored === [];
        foreach ($stored as $id => $record) {
            $stored[$id]['archived'] = true;
        }

        foreach ($display as $message) {
            $id = $message->getId();
            if ($initial || ! isset($stored[$id])) {
                $stored[$id] = ['message' => clone $message, 'archived' => true];
            }
        }

        foreach ($active as $index => $message) {
            $id = $message->getId();
            if (isset($stored[$id])) {
                $stored[$id]['archived'] = false;
                continue;
            }

            $record = ['message' => clone $message, 'archived' => false];
            if (! $initial) {
                $stored[$id] = $record;
                continue;
            }

            // Only initial reconstruction inserts internal messages before their next known neighbour.
            $position = self::nextPosition($active, $index, array_keys($stored));
            $stored = array_slice($stored, 0, $position, true)
                + [$id => $record]
                + array_slice($stored, $position, null, true);
        }

        return $stored;
    }

    /**
     * @param list<Message> $active
     * @param list<int|string> $ids
     */
    private static function nextPosition(array $active, int $index, array $ids): int
    {
        foreach (array_slice($active, $index + 1) as $next) {
            $position = array_search($next->getId(), $ids, true);
            if ($position !== false) {
                return $position;
            }
        }

        return count($ids);
    }
}
