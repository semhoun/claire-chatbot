<?php

declare(strict_types=1);

namespace App\Brain\ChatHistory;

use NeuronAI\Chat\Messages\MessageDeserializer;
use PDO;
use RuntimeException;

/**
 * One occurrence per projection. Never use message ID as a cross-projection payload key.
 *
 * @phpstan-type Rows array<string,list<array{string,string,int,string}>>
 */
final readonly class ChatMessageRows
{
    public const array BLANK = ['active' => [], 'display' => [], 'stored' => []];

    public function __construct(private PDO $pdo)
    {
    }

    /** @return Rows */
    public function read(int $historyId, bool $lock = false): array
    {
        $sql = 'SELECT projection, ordinal, message_id, message_role, archived, payload FROM chat_message'
            . ' WHERE history_id = ? ORDER BY projection, ordinal';
        if ($lock && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([$historyId]);
        $rows = self::BLANK;
        while ($row = $statement->fetch(PDO::FETCH_NUM)) {
            [$projection, $ordinal, $id, $role, $archived, $payload] = $row;
            if (! isset($rows[$projection]) || count($rows[$projection]) !== (int) $ordinal) {
                throw new RuntimeException('Invalid chat message order; refusing stale snapshot');
            }
            $rows[$projection][] = [$id, $role, (int) $archived, $payload];
        }
        return $rows;
    }

    /**
     * @param Rows $before
     * @param Rows $after
     */
    public function write(int $historyId, array $before, array $after): void
    {
        foreach ($after as $projection => $rows) {
            if (count($rows) < count($before[$projection])) {
                $this->pdo->prepare('DELETE FROM chat_message WHERE history_id = ? AND projection = ? AND ordinal >= ?')
                    ->execute([$historyId, $projection, count($rows)]);
            }
            foreach ($rows as $ordinal => $row) {
                $previous = $before[$projection][$ordinal] ?? null;
                if ($previous === $row) {
                    continue;
                }
                if ($previous === null) {
                    $insert ??= $this->pdo->prepare('INSERT INTO chat_message'
                        . ' (message_id, message_role, archived, payload, history_id, projection, ordinal)'
                        . ' VALUES (?, ?, ?, ?, ?, ?, ?)');
                    $statement = $insert;
                } else {
                    $update ??= $this->pdo->prepare('UPDATE chat_message SET message_id = ?, message_role = ?,'
                        . ' archived = ?, payload = ? WHERE history_id = ? AND projection = ? AND ordinal = ?');
                    $statement = $update;
                }
                $statement->execute([...$row, $historyId, $projection, $ordinal]);
            }
        }
    }

    /** @return array{string,string,int,string} */
    public static function row(array $message, bool $archived = false): array
    {
        foreach (['__id' => 255, 'role' => 32] as $field => $limit) {
            if (! is_string($message[$field] ?? null) || $message[$field] === '' || strlen($message[$field]) > $limit) {
                throw new RuntimeException('Invalid chat message ' . $field);
            }
        }
        return [$message['__id'], $message['role'], (int) $archived, json_encode($message, JSON_THROW_ON_ERROR)];
    }

    /** @param Rows $rows */
    public static function checkpoint(array $rows): array
    {
        $stored = array_map(static fn (array $row): string => '{"message":' . $row[3]
            . ',"archived":' . ($row[2] ? 'true' : 'false') . '}', $rows['stored']);
        return [
            'messages' => '[' . implode(',', array_column($rows['active'], 3)) . ']',
            'display_messages' => '[' . implode(',', array_column($rows['display'], 3)) . ']',
            'stored_messages' => '[' . implode(',', $stored) . ']',
        ];
    }

    /** Legacy histories and v1/v2 recovery documents share the same wire format. @return Rows */
    public static function restore(array $history): array
    {
        $rows = self::BLANK;
        $missing = [];
        foreach (['active' => 'messages', 'display' => 'display_messages', 'stored' => 'stored_messages'] as $view => $key) {
            $json = $view === 'stored' ? ($history[$key] ?? '[]') : $history[$key];
            // Keep nested tool objects (including {}) distinct from arrays.
            $items = json_decode($json, false, flags: JSON_THROW_ON_ERROR);
            if (! is_array($items)) {
                throw new RuntimeException('Invalid chat history projection');
            }
            foreach ($items as $index => $item) {
                if ($view === 'stored' && ! is_bool($item->archived ?? null)) {
                    throw new RuntimeException('Invalid chat archive flag');
                }
                $message = (array) ($view === 'stored' ? $item->message : $item);
                if (! isset($message['__id'])) {
                    $missing[$view][$index] = true;
                    $message['__id'] = 'legacy-' . hash('sha256', json_encode([
                        $history['user_id'], $history['thread_id'], $view, $index, $message,
                    ], JSON_THROW_ON_ERROR));
                }
                $rows[$view][] = self::row($message, $view === 'stored' && $item->archived);
            }
        }

        // A summarized active tail matches the latest visible occurrences, not the first equal text.
        if (isset($missing['active'])) {
            $cursor = count($rows['display']) - 1;
            foreach (array_reverse($rows['active'], true) as $i => $row) {
                for ($j = $cursor; $j >= 0; --$j) {
                    $visible = $rows['display'][$j];
                    if (isset($missing['active'][$i])) {
                        if (self::fingerprint($row[3]) !== self::fingerprint($visible[3])) {
                            continue;
                        }
                        $message = (array) json_decode($row[3], false, flags: JSON_THROW_ON_ERROR);
                        $message['__id'] = $visible[0];
                        $rows['active'][$i] = self::row($message);
                    } elseif ($row[0] !== $visible[0]) {
                        continue;
                    }
                    $cursor = $j - 1;
                    break;
                }
            }
        }

        if ($rows['stored'] === []) {
            $activeIds = array_flip(array_column($rows['active'], 0));
            $archive = [];
            foreach ($rows['display'] as $row) {
                $row[2] = (int) ! isset($activeIds[$row[0]]);
                $archive[$row[0]] = $row;
            }
            // Place internal context immediately before its next known active neighbour.
            $next = null;
            $pending = [];
            foreach (array_reverse($rows['active']) as $row) {
                if (isset($archive[$row[0]])) {
                    $next = $row[0];
                } else {
                    $pending[$next ?? ''][] = $row;
                }
            }
            foreach ($archive as $id => $row) {
                array_push($rows['stored'], ...array_reverse($pending[$id] ?? []));
                $rows['stored'][] = $row;
            }
            array_push($rows['stored'], ...array_reverse($pending[''] ?? []));
        }
        return $rows;
    }

    private static function fingerprint(string $payload): string
    {
        $data = new MessageDeserializer()->deserialize(json_decode($payload, true, flags: JSON_THROW_ON_ERROR))
            ->jsonSerialize();
        unset($data['__id'], $data['__meta'][UserChatHistory::MESSAGE_ID_METADATA],
            $data['__meta'][UserChatHistory::AUDIO_REQUEST_ID_METADATA]);
        return json_encode($data, JSON_THROW_ON_ERROR);
    }
}
