<?php

declare(strict_types=1);

namespace Migrations;

use App\Brain\ChatHistory\ChatMessageRows;
use App\Services\TelegramDelivery;
use App\Services\TurnNotification;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use InvalidArgumentException;
use JsonException;

class Version20261225120000 extends BaseMigration
{
    public const array PREFERENCES = [
        'brain_avatar' => 'VARCHAR(255)', 'comfyui_workflow' => 'VARCHAR(255)',
        'layout_mode' => 'VARCHAR(255)', 'audio_voice' => 'VARCHAR(255)',
        'audio_dictation_mode' => 'VARCHAR(255)', 'audio_enabled' => 'BOOLEAN',
        'audio_auto_generate' => 'BOOLEAN', 'long_term_memory_enabled' => 'BOOLEAN',
        'semantic_memory_enabled' => 'BOOLEAN',
    ];

    public const array SESSION = [
        'logged' => 'BOOLEAN', 'user_id' => 'VARCHAR(64)', 'thread_id' => 'VARCHAR(255)',
    ] + self::PREFERENCES;

    public function getDescription(): string
    {
        return 'Create relational storage and backfill existing JSON records';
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
        $mysql = $this->isMySqlPlatform($this->connection->getDatabasePlatform());
        $id = $mysql ? 'BIGINT UNSIGNED' : 'BIGINT';
        $text = $mysql ? 'LONGTEXT' : 'TEXT';
        $this->addSql("CREATE TABLE chat_message (history_id $id NOT NULL, projection VARCHAR(8) NOT NULL,"
            . ' ordinal INTEGER NOT NULL, message_id VARCHAR(255) NOT NULL, message_role VARCHAR(32) NOT NULL,'
            . " archived SMALLINT NOT NULL, payload $text NOT NULL, PRIMARY KEY (history_id, projection, ordinal),"
            . ' FOREIGN KEY (history_id) REFERENCES chat_history(id) ON DELETE CASCADE)');
        $this->addSql('CREATE INDEX idx_chat_message_identity ON chat_message (history_id, message_id)');
        foreach ($this->connection->iterateAssociative('SELECT * FROM chat_history') as $history) {
            foreach (ChatMessageRows::restore($history) as $projection => $rows) {
                foreach ($rows as $ordinal => $row) {
                    $this->addSql('INSERT INTO chat_message'
                        . ' (history_id, projection, ordinal, message_id, message_role, archived, payload)'
                        . ' VALUES (?, ?, ?, ?, ?, ?, ?)', [$history['id'], $projection, $ordinal, ...$row]);
                }
            }
        }
    }

    protected function downMessages(): void
    {
        $this->addSql('DROP TABLE chat_message');
    }

    protected function upPreferences(): void
    {
        $mysql = $this->isMySqlPlatform($this->platform);
        $document = $mysql ? 'LONGTEXT' : 'TEXT';
        if ($this->isSqlitePlatform($this->platform)) {
            // Version20251122210810 did not declare account.id as a SQLite primary key.
            $this->abortIf($this->connection->fetchOne(
                'SELECT 1 FROM account GROUP BY id HAVING COUNT(*) > 1 LIMIT 1',
            ) !== false, 'Resolve duplicate account IDs before migrating SQLite preferences.');
            $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS uk_preference_owner ON account (id)');
        }
        $columns = [];
        foreach (self::PREFERENCES as $key => $type) {
            $columns[] = "$key $type";
        }
        $this->addSql('CREATE TABLE account_preference (account_id VARCHAR(64) PRIMARY KEY, '
            . implode(', ', $columns) . ", extra_data $document, "
            . 'FOREIGN KEY (account_id) REFERENCES account(id) ON DELETE CASCADE)');
        foreach (self::SESSION + ['extra_data' => $document] as $key => $type) {
            $this->addSql("ALTER TABLE telegram_session ADD COLUMN $key $type");
        }

        foreach ($this->connection->iterateAssociative('SELECT id, params FROM account') as $row) {
            $values = self::split($row['params'], false, $row['id']);
            $keys = implode(', ', array_keys($values));
            $slots = implode(', ', array_fill(0, count($values), '?'));
            $this->addSql("INSERT INTO account_preference (account_id, $keys) VALUES (?, $slots)",
                [$row['id'], ...array_values($values)]);
        }
        $sql = 'SELECT s.id, s.telegram_id, s.session_data, a.params FROM telegram_session s '
            . 'LEFT JOIN account a ON a.telegram_id = s.telegram_id';
        foreach ($this->connection->iterateAssociative($sql) as $row) {
            $values = self::split($row['session_data'], true, $row['telegram_id'], $row['params']);
            $assign = implode(', ', array_map(static fn ($key) => "$key = ?", array_keys($values)));
            $keepTimestamp = $mysql ? ', updated_at = updated_at' : '';
            $this->addSql("UPDATE telegram_session SET $assign$keepTimestamp WHERE id = ?",
                [...array_values($values), $row['id']]);
        }
        foreach (['account_preference' => 'preference', 'telegram_session' => 'session'] as $table => $name) {
            $this->addSql("CREATE INDEX idx_{$name}_brain ON $table (brain_avatar)");
            $this->addSql("CREATE INDEX idx_{$name}_workflow ON $table (comfyui_workflow)");
        }
    }

    public static function split(?string $json, bool $session, string $id, ?string $params = null): array
    {
        try {
            $data = json_decode($json ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $shared = json_decode($params ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new AbortMigration("Invalid preferences or session for $id", previous: $error);
        }
        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new AbortMigration("Expected preference or session map for $id");
        }
        if ($session) {
            if ((string) ($data['telegram_id'] ?? $id) !== $id) {
                throw new AbortMigration("Conflicting Telegram identity for $id");
            }
            unset($data['telegram_id']);
        }
        $values = [];
        foreach ($session ? self::SESSION : self::PREFERENCES as $column => $type) {
            $key = $column === 'thread_id' ? 'threadId' : $column;
            $value = $data[$key] ?? null;
            unset($data[$key]);
            // Legacy sessions copied account settings. Keep distinct channel selections, not identical copies.
            if ($session && isset(self::PREFERENCES[$key]) && ($shared[$key] ?? null) === $value) {
                $value = null;
            }
            if ($value !== null) {
                if ($type === 'BOOLEAN' && is_bool($value)) {
                    $value = (int) $value;
                } elseif ($type === 'BOOLEAN' || ! is_string($value)
                    || mb_strlen($value) > ($column === 'user_id' ? 64 : 255)) {
                    throw new AbortMigration("Invalid $column for $id");
                }
            }
            $values[$column] = $value;
        }
        $values['extra_data'] = $data === [] ? null : json_encode($data, JSON_THROW_ON_ERROR);
        return $values;
    }

    protected function downPreferences(): void
    {
        $this->addSql('DROP TABLE account_preference');
        // Keep the SQLite index: legacy foreign keys still require unique account identifiers.
        $suffix = $this->isMySqlPlatform($this->platform) ? ' ON telegram_session' : '';
        $this->addSql('DROP INDEX idx_session_brain' . $suffix);
        $this->addSql('DROP INDEX idx_session_workflow' . $suffix);
        foreach (array_keys(self::SESSION + ['extra_data' => 'TEXT']) as $column) {
            $this->addSql("ALTER TABLE telegram_session DROP COLUMN $column");
        }
    }

    protected function upAddons(): void
    {
        $mysql = $this->isMySqlPlatform($this->connection->getDatabasePlatform());
        $text = $mysql ? 'LONGTEXT' : 'TEXT';
        $columns = [
            'brain_type' => "VARCHAR(8) CHECK (brain_type IN ('agent', 'rag'))",
            'name' => 'VARCHAR(120)', 'description' => 'TEXT', 'avatar' => $text, 'instruction' => $text,
            'theme_id' => 'VARCHAR(32)' . ($mysql ? '' : ' REFERENCES theme(id)'),
            'label' => 'VARCHAR(120)', 'workflow' => $text,
        ];
        foreach ($columns as $name => $type) {
            $this->addSql("ALTER TABLE addon ADD COLUMN $name $type");
        }
        $this->addSql('CREATE INDEX idx_addon_theme ON addon (theme_id)');
        if ($mysql) {
            $this->addSql('ALTER TABLE addon ADD CONSTRAINT fk_addon_theme FOREIGN KEY (theme_id) REFERENCES theme(id)');
        }
        $this->addSql(<<<'SQL'
            CREATE TABLE addon_welcome (
                addon_id VARCHAR(32) NOT NULL,
                ordinal INTEGER NOT NULL CHECK (ordinal >= 0),
                message TEXT NOT NULL,
                PRIMARY KEY (addon_id, ordinal),
                FOREIGN KEY (addon_id) REFERENCES addon(id) ON DELETE CASCADE
            )
            SQL);

        $themes = $this->connection->fetchAllKeyValue('SELECT slug, id FROM theme');
        foreach ($this->connection->iterateAssociative('SELECT * FROM addon') as $row) {
            [$fields, $welcomes] = self::extract($row, $themes);
            $this->addSql(<<<'SQL'
                UPDATE addon SET brain_type = ?, name = ?, description = ?, avatar = ?, instruction = ?,
                    theme_id = ?, label = ?, workflow = ? WHERE id = ?
                SQL, [...array_values($fields), $row['id']]);
            foreach ($welcomes as $ordinal => $message) {
                $this->addSql('INSERT INTO addon_welcome (addon_id, ordinal, message) VALUES (?, ?, ?)', [
                    $row['id'], $ordinal, $message,
                ]);
            }
        }
    }

    /** @return array{array<string, ?string>, list<string>} */
    public static function extract(array $row, array $themes): array
    {
        $error = 'Cannot normalize addon ' . $row['slug'];
        try {
            $source = json_decode($row['definition'], flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new AbortMigration($error, previous: $exception);
        }
        $brain = $row['family'] === 'brain';
        $required = $brain ? ['name', 'instruction'] : ['label', 'workflow'];
        $allowed = $brain ? [...$required, 'type', 'description', 'avatar', 'theme', 'welcomes'] : $required;
        $data = (array) $source;
        if (! is_object($source) || array_diff(array_keys($data), $allowed)
            || array_diff($required, array_keys($data))) {
            throw new AbortMigration("$error: unexpected or missing fields");
        }
        foreach ($data as $key => $value) {
            if ($key === 'welcomes'
                ? ! is_array($value) || ! array_all($value, static fn (mixed $message): bool => is_string($message))
                : ! is_string($value)) {
                throw new AbortMigration("$error: invalid $key");
            }
        }
        if (isset($data['theme']) && ! isset($themes[$data['theme']])) {
            throw new AbortMigration("$error: unknown theme");
        }
        if (! in_array($data['type'] ?? 'agent', ['agent', 'rag'], true)
            || mb_strlen($data['name'] ?? $data['label']) > 120) {
            throw new AbortMigration("$error: invalid type or label");
        }

        return [[
            'brain_type' => $brain ? ($data['type'] ?? 'agent') : null,
            'name' => $data['name'] ?? null, 'description' => $data['description'] ?? null,
            'avatar' => $data['avatar'] ?? null, 'instruction' => $data['instruction'] ?? null,
            'theme_id' => isset($data['theme']) ? $themes[$data['theme']] : null,
            'label' => $data['label'] ?? null, 'workflow' => $data['workflow'] ?? null,
        ], $data['welcomes'] ?? []];
    }

    protected function downAddons(): void
    {
        $this->addSql('DROP TABLE addon_welcome');
        $mysql = $this->isMySqlPlatform($this->platform);
        if ($mysql) {
            $this->addSql('ALTER TABLE addon DROP FOREIGN KEY fk_addon_theme');
        }
        $this->addSql('DROP INDEX idx_addon_theme' . ($mysql ? ' ON addon' : ''));
        foreach (['brain_type', 'name', 'description', 'avatar', 'instruction', 'theme_id', 'label', 'workflow'] as $name) {
            $this->addSql("ALTER TABLE addon DROP COLUMN $name");
        }
    }

    protected function upDeliveries(): void
    {
        $mysql = $this->isMySqlPlatform($this->connection->getDatabasePlatform());
        $text = $mysql ? 'LONGTEXT' : 'TEXT';
        $binary = $mysql ? ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin' : '';
        $this->addSql('ALTER TABLE telegram_generation ADD COLUMN stopped SMALLINT NOT NULL DEFAULT 0');
        $this->addSql("ALTER TABLE telegram_generation ADD COLUMN voice $text DEFAULT NULL");
        $this->addSql("ALTER TABLE telegram_generation ADD COLUMN voice_emotion $text DEFAULT NULL");
        $this->addSql('ALTER TABLE telegram_generation ADD COLUMN voice_max_chars BIGINT DEFAULT NULL');
        $this->addSql('CREATE TABLE telegram_generation_delivery (generation_id VARCHAR(64) NOT NULL, '
            . "step_key VARCHAR(255)$binary NOT NULL, status VARCHAR(16) NOT NULL, "
            . "attempts BIGINT DEFAULT NULL, last_error $text DEFAULT NULL, "
            . 'PRIMARY KEY (generation_id, step_key), '
            . 'FOREIGN KEY (generation_id) REFERENCES telegram_generation (id))');

        $sql = 'SELECT id, deliveries FROM telegram_generation WHERE deliveries IS NOT NULL';
        foreach ($this->connection->iterateAssociative($sql) as $row) {
            [$parent, $steps] = self::legacy($row);
            if ($parent['stopped'] || $parent['voice'] !== null) {
                $this->addSql('UPDATE telegram_generation SET stopped = ?, voice = ?, voice_emotion = ?, '
                    . 'voice_max_chars = ? WHERE id = ?', [...array_values($parent), $row['id']]);
            }
            foreach ($steps as $key => $step) {
                $this->addSql('INSERT INTO telegram_generation_delivery '
                    . '(generation_id, step_key, status, attempts, last_error) VALUES (?, ?, ?, ?, ?)',
                    [$row['id'], $key, $step['status'], $step['attempts'], $step['last_error']]);
            }
        }
    }

    public static function legacy(array $row): array
    {
        try {
            $data = json_decode($row['deliveries'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($data) || (array_key_exists('_terminal', $data)
                && $data['_terminal'] !== ['status' => 'stopped'])) {
                throw new InvalidArgumentException('Invalid delivery metadata');
            }
            $stopped = (int) isset($data['_terminal']);
            unset($data['_terminal']);
            [$plan, $steps] = TelegramDelivery::columns($data);
            ksort($steps);
            return [['stopped' => $stopped] + $plan, $steps];
        } catch (JsonException | InvalidArgumentException $exception) {
            throw new AbortMigration('Invalid Telegram deliveries for ' . $row['id'], previous: $exception);
        }
    }

    protected function downDeliveries(): void
    {
        $this->addSql('DROP TABLE telegram_generation_delivery');
        foreach (['stopped', 'voice', 'voice_emotion', 'voice_max_chars'] as $column) {
            $this->addSql("ALTER TABLE telegram_generation DROP COLUMN $column");
        }
    }

    protected function upSources(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $mysql = $this->isMySqlPlatform($platform);
        $this->abortIf(! $mysql && ! $this->isSqlitePlatform($platform)
            && ! $this->isPostgreSqlPlatform($platform), 'Unsupported semantic memory database');

        $this->addSql('CREATE TABLE semantic_memory_excerpt_source ('
            . 'excerpt_id VARCHAR(64) NOT NULL, source_position INTEGER NOT NULL, message_id VARCHAR(255) NOT NULL, '
            . 'PRIMARY KEY (excerpt_id, source_position), '
            . 'FOREIGN KEY (excerpt_id) REFERENCES semantic_memory_excerpt (id) ON DELETE CASCADE)');
        $this->addSql('CREATE INDEX idx_semantic_source_message '
            . 'ON semantic_memory_excerpt_source (message_id, excerpt_id)');

        $sql = 'SELECT id, source_ids FROM semantic_memory_excerpt ORDER BY id';
        foreach ($this->connection->iterateAssociative($sql) as $row) {
            foreach (self::decode($row['source_ids'], $row['id']) as $position => $id) {
                $this->addSql('INSERT INTO semantic_memory_excerpt_source (excerpt_id, source_position, message_id) '
                    . 'VALUES (?, ?, ?)', [$row['id'], $position, $id]);
            }
        }
    }

    /** @return list<string> */
    public static function decode(string $json, string $excerpt): array
    {
        try {
            $ids = json_decode($json, false, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new AbortMigration("Malformed semantic source JSON for excerpt $excerpt", 0, $error);
        }
        if (! is_array($ids)) {
            throw new AbortMigration("Expected a semantic source list for excerpt $excerpt");
        }
        foreach ($ids as $id) {
            if (! is_string($id) || $id === '' || mb_strlen($id) > 255 || str_contains($id, "\0")) {
                throw new AbortMigration("Invalid semantic message ID for excerpt $excerpt");
            }
        }
        return $ids;
    }

    protected function downSources(): void
    {
        $this->addSql('DROP TABLE semantic_memory_excerpt_source');
    }

    protected function upNotifications(): void
    {
        foreach (TurnNotification::COLUMNS as $column) {
            $this->addSql("ALTER TABLE chat_turn ADD COLUMN $column TEXT NULL");
        }
        $this->addSql("ALTER TABLE chat_turn ADD COLUMN notification_types CHAR(7) NOT NULL DEFAULT '-------'");

        foreach ($this->connection->iterateAssociative('SELECT id, notification FROM chat_turn') as $row) {
            $data = json_decode($row['notification'], true, flags: JSON_THROW_ON_ERROR);
            if ($data === []) {
                continue;
            }
            $fields = TurnNotification::columns($data);
            $set = implode(' = ?, ', array_keys($fields)) . ' = ?';
            $this->addSql("UPDATE chat_turn SET $set WHERE id = ?", [...array_values($fields), $row['id']]);
        }
    }

    protected function downNotifications(): void
    {
        foreach ([...array_values(TurnNotification::COLUMNS), 'notification_types'] as $column) {
            $this->addSql("ALTER TABLE chat_turn DROP COLUMN $column");
        }
    }
}
