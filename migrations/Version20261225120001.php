<?php

declare(strict_types=1);

namespace Migrations;

use App\Brain\ChatHistory\ChatMessageRows;
use App\Services\TelegramDelivery;
use App\Services\TurnNotification;
use Doctrine\DBAL\Schema\Schema;
use Migrations\Version20261225120000 as Backfill;

class Version20261225120001 extends BaseMigration
{
    private const string COLUMNS = 'id, stopped, voice, voice_emotion, voice_max_chars';

    public function getDescription(): string
    {
        return 'Verify all normalized records before retiring legacy JSON columns';
    }

    public function up(Schema $schema): void
    {
        $this->upMessages();
        $this->upPreferences();
        $this->upAddons();
        $this->upDeliveries();
        $this->upSources();
        $this->upNotifications();
    }

    public function down(Schema $schema): void
    {
        $this->downNotifications();
        $this->downSources();
        $this->downDeliveries();
        $this->downAddons();
        $this->downPreferences();
        $this->downMessages();
    }

    protected function upMessages(): void
    {
        $store = new ChatMessageRows($this->connection->getNativeConnection());
        foreach ($this->connection->iterateAssociative('SELECT * FROM chat_history') as $history) {
            $this->abortIf($store->read((int) $history['id']) !== ChatMessageRows::restore($history),
                'Chat message backfill mismatch for history ' . $history['id']);
        }
        foreach (['messages', 'display_messages', 'stored_messages'] as $column) {
            $this->addSql('ALTER TABLE chat_history DROP COLUMN ' . $column);
        }
    }

    protected function downMessages(): void
    {
        $text = $this->isMySqlPlatform($this->connection->getDatabasePlatform()) ? 'LONGTEXT' : 'TEXT';
        foreach (['messages', 'display_messages', 'stored_messages'] as $column) {
            $this->addSql("ALTER TABLE chat_history ADD COLUMN $column $text DEFAULT NULL");
        }
        $store = new ChatMessageRows($this->connection->getNativeConnection());
        foreach ($this->connection->fetchFirstColumn('SELECT id FROM chat_history') as $id) {
            $snapshot = ChatMessageRows::checkpoint($store->read((int) $id));
            $this->addSql('UPDATE chat_history SET messages = ?, display_messages = ?, stored_messages = ?,'
                . ' updated_at = updated_at WHERE id = ?', [...array_values($snapshot), $id]);
        }
    }

    protected function upPreferences(): void
    {
        $sql = 'SELECT a.id, a.params, p.* FROM account a LEFT JOIN account_preference p ON a.id = p.account_id';
        foreach ($this->connection->iterateAssociative($sql) as $row) {
            $this->abortIf($row['account_id'] === null, 'Missing preference for ' . $row['id']);
            $this->verify($row, Backfill::split($row['params'], false, $row['id']));
        }
        $sql = 'SELECT s.*, a.params FROM telegram_session s LEFT JOIN account a ON a.telegram_id = s.telegram_id';
        foreach ($this->connection->iterateAssociative($sql) as $row) {
            $this->verify($row, Backfill::split($row['session_data'], true, $row['telegram_id'], $row['params']));
        }
        $this->addSql('ALTER TABLE account DROP COLUMN params');
        $this->addSql('ALTER TABLE telegram_session DROP COLUMN session_data');
    }

    private function verify(array $row, array $expected): void
    {
        foreach ($expected as $key => $value) {
            $actual = $row[$key];
            if (is_int($value)) {
                $actual = match ($actual) {
                    true, 't', '1' => 1,
                    false, 'f', '0' => 0,
                    default => $actual,
                };
            }
            $this->abortIf($actual !== $value, "Preference backfill mismatch: $key for " . $row['id']);
        }
    }

    protected function downPreferences(): void
    {
        $mysql = $this->isMySqlPlatform($this->platform);
        $type = $mysql ? 'LONGTEXT' : 'TEXT';
        $this->addSql("ALTER TABLE account ADD COLUMN params $type");
        $this->addSql("ALTER TABLE telegram_session ADD COLUMN session_data $type"
            . ($mysql ? '' : " NOT NULL DEFAULT '{}'"));
        foreach ($this->connection->iterateAssociative('SELECT * FROM account_preference') as $row) {
            $data = $this->restore($row, Backfill::PREFERENCES);
            $this->addSql('UPDATE account SET params = ? WHERE id = ?', [
                $data === [] ? null : json_encode($data, JSON_THROW_ON_ERROR), $row['account_id'],
            ]);
        }
        $sql = 'SELECT s.*, a.id AS owner FROM telegram_session s LEFT JOIN account a ON a.telegram_id = s.telegram_id';
        foreach ($this->connection->iterateAssociative($sql) as $row) {
            $data = ['telegram_id' => $row['telegram_id']] + $this->restore($row, Backfill::SESSION);
            if ($row['owner'] !== null) {
                $shared = $this->connection->fetchAssociative(
                    'SELECT * FROM account_preference WHERE account_id = ?', [$row['owner']],
                );
                if ($shared !== false) {
                    $data += $this->restore($shared, Backfill::PREFERENCES);
                }
            }
            $keepTimestamp = $mysql ? ', updated_at = updated_at' : '';
            $this->addSql("UPDATE telegram_session SET session_data = ?$keepTimestamp WHERE id = ?",
                [json_encode($data, JSON_THROW_ON_ERROR), $row['id']]);
        }
        if ($mysql) {
            $this->addSql('ALTER TABLE telegram_session MODIFY session_data LONGTEXT NOT NULL');
        }
    }

    private function restore(array $row, array $columns): array
    {
        $data = json_decode($row['extra_data'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        foreach ($columns as $column => $type) {
            if ($row[$column] !== null) {
                $data[$column === 'thread_id' ? 'threadId' : $column] = $type === 'BOOLEAN'
                    ? $this->platform->convertFromBoolean($row[$column]) : $row[$column];
            }
        }
        return $data;
    }

    protected function upAddons(): void
    {
        $db = $this->connection;
        $themes = $db->fetchAllKeyValue('SELECT slug, id FROM theme');
        $messages = [];
        $sql = 'SELECT addon_id, ordinal, message FROM addon_welcome ORDER BY addon_id, ordinal';
        foreach ($db->iterateAssociative($sql) as $welcome) {
            $messages[$welcome['addon_id']][(int) $welcome['ordinal']] = $welcome['message'];
        }
        foreach ($db->iterateAssociative('SELECT * FROM addon') as $row) {
            [$fields, $welcomes] = Backfill::extract($row, $themes);
            $error = 'Addon backfill mismatch: ' . $row['slug'];
            foreach ($fields as $key => $expected) {
                $this->abortIf($row[$key] !== $expected, "$error ($key)");
            }
            $this->abortIf(($messages[$row['id']] ?? []) !== $welcomes, "$error (welcomes)");
            unset($messages[$row['id']]);
        }
        $this->abortIf($messages !== [], 'Orphan addon welcome messages');
        $this->addSql('ALTER TABLE addon DROP COLUMN definition');
    }

    protected function downAddons(): void
    {
        $this->addSql("ALTER TABLE addon ADD COLUMN definition JSON NOT NULL DEFAULT ('{}')");
        $welcomes = [];
        $sql = 'SELECT addon_id, message FROM addon_welcome ORDER BY addon_id, ordinal';
        foreach ($this->connection->iterateAssociative($sql) as $row) {
            $welcomes[$row['addon_id']][] = $row['message'];
        }
        $sql = 'SELECT a.*, t.slug AS theme_slug FROM addon a LEFT JOIN theme t ON t.id = a.theme_id';
        foreach ($this->connection->iterateAssociative($sql) as $row) {
            $definition = $row['family'] === 'workflow'
                ? ['label' => $row['label'], 'workflow' => $row['workflow']]
                : array_filter([
                    'type' => $row['brain_type'], 'name' => $row['name'], 'description' => $row['description'],
                    'avatar' => $row['avatar'], 'instruction' => $row['instruction'], 'theme' => $row['theme_slug'],
                    'welcomes' => $welcomes[$row['id']] ?? [],
                ], static fn (mixed $value): bool => $value !== null);
            $this->addSql('UPDATE addon SET definition = ? WHERE id = ?', [
                json_encode($definition, JSON_THROW_ON_ERROR), $row['id'],
            ]);
        }
    }

    protected function upDeliveries(): void
    {
        $sql = 'SELECT ' . self::COLUMNS . ', deliveries FROM telegram_generation';
        foreach ($this->connection->iterateAssociative($sql) as $row) {
            [$expected, $steps] = Backfill::legacy($row);
            $actual = ['stopped' => (int) $row['stopped'], 'voice' => $row['voice'],
                'voice_emotion' => $row['voice_emotion'],
                'voice_max_chars' => $row['voice_max_chars'] === null ? null : (int) $row['voice_max_chars']];
            $stored = TelegramDelivery::steps($this->connection, $row['id']);
            $this->abortIf($expected !== $actual || $steps !== $stored,
                'Telegram delivery backfill mismatch for ' . $row['id']);
        }
        $this->addSql('ALTER TABLE telegram_generation DROP COLUMN deliveries');
    }

    protected function downDeliveries(): void
    {
        $text = $this->isMySqlPlatform($this->connection->getDatabasePlatform()) ? 'LONGTEXT' : 'TEXT';
        $this->addSql("ALTER TABLE telegram_generation ADD COLUMN deliveries $text DEFAULT NULL");
        $sql = 'SELECT ' . self::COLUMNS . ' FROM telegram_generation';
        foreach ($this->connection->iterateAssociative($sql) as $row) {
            $data = TelegramDelivery::load($this->connection, $row);
            if ($row['stopped']) {
                $data['_terminal'] = ['status' => 'stopped'];
            }
            if ($data !== []) {
                $this->addSql('UPDATE telegram_generation SET deliveries = ? WHERE id = ?',
                    [json_encode($data, JSON_THROW_ON_ERROR), $row['id']]);
            }
        }
    }

    protected function upSources(): void
    {
        $count = 0;
        foreach ($this->excerpts(true) as [$id, $json, $ids]) {
            $this->abortIf(Backfill::decode($json, $id) !== $ids,
                "Semantic source mismatch for excerpt $id");
            $count += count($ids);
        }
        $stored = $this->connection->fetchOne('SELECT COUNT(*) FROM semantic_memory_excerpt_source');
        $this->abortIf($count !== (int) $stored, 'Unexpected orphaned semantic references');
        $this->addSql('ALTER TABLE semantic_memory_excerpt DROP COLUMN source_ids');
    }

    protected function downSources(): void
    {
        $mysql = $this->isMySqlPlatform($this->connection->getDatabasePlatform());
        $this->addSql('ALTER TABLE semantic_memory_excerpt ADD COLUMN source_ids '
            . ($mysql ? 'LONGTEXT NULL' : "TEXT NOT NULL DEFAULT '[]'"));
        foreach ($this->excerpts(false) as [$id, , $ids]) {
            $this->addSql('UPDATE semantic_memory_excerpt SET source_ids = ? WHERE id = ?',
                [json_encode($ids, JSON_THROW_ON_ERROR), $id]);
        }
        if ($mysql) {
            $this->addSql('ALTER TABLE semantic_memory_excerpt MODIFY source_ids LONGTEXT NOT NULL');
        }
    }

    /** @return \Generator<int, array{string, ?string, list<string>}> */
    private function excerpts(bool $legacy): \Generator
    {
        $sql = 'SELECT e.id, ' . ($legacy ? 'e.source_ids' : 'NULL AS source_ids')
            . ', s.excerpt_id, s.source_position, s.message_id FROM semantic_memory_excerpt e'
            . ' LEFT JOIN semantic_memory_excerpt_source s ON e.id = s.excerpt_id ORDER BY e.id, s.source_position';
        $id = $json = null;
        $ids = [];
        foreach ($this->connection->iterateAssociative($sql) as $row) {
            if ($id !== $row['id']) {
                if ($id !== null) {
                    yield [$id, $json, $ids];
                }
                $id = $row['id'];
                $json = $row['source_ids'];
                $ids = [];
            }
            if ($row['excerpt_id'] !== null) {
                $this->abortIf($row['excerpt_id'] !== $id || (int) $row['source_position'] !== count($ids),
                    "Invalid semantic reference order for excerpt $id");
                $ids[] = $row['message_id'];
            }
        }
        if ($id !== null) {
            yield [$id, $json, $ids];
        }
    }

    protected function upNotifications(): void
    {
        foreach ($this->rows() as $row) {
            $expected = json_decode($row['notification'], true, flags: JSON_THROW_ON_ERROR);
            ksort($expected);
            $actual = TurnNotification::fromRow($row);
            ksort($actual);
            $this->abortIf($expected !== $actual, 'Chat turn destination mismatch');
        }
        $this->addSql('ALTER TABLE chat_turn DROP COLUMN notification');
    }

    protected function downNotifications(): void
    {
        $text = $this->isMySqlPlatform($this->connection->getDatabasePlatform()) ? 'LONGTEXT' : 'TEXT';
        $this->addSql("ALTER TABLE chat_turn ADD COLUMN notification $text NOT NULL DEFAULT ('{}')");
        foreach ($this->rows(false) as $row) {
            $this->addSql('UPDATE chat_turn SET notification = ? WHERE id = ?', [
                json_encode(TurnNotification::fromRow($row), JSON_THROW_ON_ERROR), $row['id'],
            ]);
        }
    }

    private function rows(bool $legacy = true): iterable
    {
        $columns = implode(', ', TurnNotification::COLUMNS);
        return $this->connection->iterateAssociative('SELECT id, notification_types, ' . $columns
            . ($legacy ? ', notification' : '') . ' FROM chat_turn');
    }
}
