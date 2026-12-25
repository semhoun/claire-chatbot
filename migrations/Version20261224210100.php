<?php

declare(strict_types=1);

namespace Migrations;

use DirectoryIterator;
use JsonException;
use stdClass;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Psr\Log\LoggerInterface;
use Symfony\Component\Yaml\Yaml;

use App\Services\Settings;
use App\Services\ThemeValidator;

final class Version20261224210100 extends BaseMigration
{
    private readonly ThemeValidator $validator;

    public function __construct(Connection $connection, LoggerInterface $logger, private readonly ?string $path = null)
    {
        parent::__construct($connection, $logger);
    }

    public function getDescription(): string
    {
        return 'Import shared themes and freeze legacy assistant overrides as independent themes';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->validator = new ThemeValidator();
        $legacy = $this->presets();
        $catalog = $legacy;
        $reserved = [];
        foreach ($this->connection->iterateAssociative('SELECT slug, active, definition FROM theme') as $row) {
            $slug = $row['slug'];
            $reserved[$slug] = true;
            unset($catalog[$slug]);
            if ($row['active']) {
                $catalog[$slug] = $this->validate((array) $this->decode($row['definition'], "theme $slug"), $slug);
            }
        }
        $this->abortIf(! isset($catalog['cyberpunk']), 'Default theme cyberpunk must be active.');
        foreach ($catalog as $slug => $definition) {
            if (! isset($reserved[$slug])) {
                $this->insert($slug, $definition);
                $reserved[$slug] = true;
            }
        }

        $sql = "SELECT id, slug, definition FROM addon WHERE family = 'brain' ORDER BY slug";
        foreach ($this->connection->iterateAssociative($sql) as $row) {
            $source = 'brain ' . $row['slug'];
            $brain = $this->decode($row['definition'], $source);
            if (! property_exists($brain, 'theme')) {
                continue;
            }
            $theme = $brain->theme;
            $this->abortIf(! is_string($theme) && ! $theme instanceof stdClass, "$source: invalid theme");
            $preset = is_string($theme) ? $theme : ((array) $theme + ['preset' => 'cyberpunk'])['preset'];
            $this->abortIf(! is_string($preset), "$source: invalid preset");
            $this->abortIf(! isset($catalog[$preset]), "$source: unknown or inactive theme $preset");
            if (is_string($theme)) {
                continue;
            }

            unset($theme->preset);
            $overrides = (array) $theme + ['tokens' => new stdClass(), 'variants' => new stdClass()];
            // Legacy associative JSON encoding turned empty maps into lists.
            foreach (['tokens', 'variants'] as $key) {
                if ($overrides[$key] === []) {
                    $overrides[$key] = new stdClass();
                }
            }
            $overrides = $this->validate($overrides, $source);
            // Existing SQL edits win for shared references, not for the historical rendering we freeze.
            $base = $legacy[$preset] ?? $catalog[$preset];
            $merged = [
                'tokens' => array_replace($base['tokens'], $overrides['tokens']),
                'variants' => array_replace($base['variants'], $overrides['variants']),
            ];
            $brain->theme = $preset;
            if ($merged !== $base) {
                $stem = 'brain-' . str_replace('_', '-', $row['slug']);
                $slug = substr($stem, 0, 64);
                for ($i = 2; isset($reserved[$slug]); ++$i) {
                    $suffix = '-' . $i;
                    $slug = substr($stem, 0, 64 - strlen($suffix)) . $suffix;
                }
                $this->insert($slug, $merged);
                $reserved[$slug] = true;
                $brain->theme = $slug;
            }
            $this->addSql('UPDATE addon SET definition = ?, version = version + 1 WHERE id = ?', [
                json_encode($brain, JSON_THROW_ON_ERROR), $row['id'],
            ]);
        }
    }

    private function presets(): array
    {
        $catalog = [];
        foreach (['cyberpunk', 'dark', 'energy', 'light', 'neon', 'romantic'] as $slug) {
            $catalog[$slug] = $this->yaml(__DIR__ . "/Version20261224210100/$slug.yaml");
        }
        $settings = require Settings::getAppRoot() . '/config/settings/themes.php';
        $path = $this->path ?? $settings['path'] ?? Settings::getAppRoot() . '/config/themes';
        $this->abortIf(! is_string($path) || str_contains($path, '://') || ! is_dir($path) || ! is_readable($path),
            'Check the local themes.path before importing themes.');
        foreach (new DirectoryIterator($path) as $file) {
            if ($file->getExtension() !== 'yaml') {
                continue;
            }
            $slug = $file->getBasename('.yaml');
            $definition = $this->yaml($file->getPathname());
            if (($catalog[$slug] ?? null) !== $definition) {
                $catalog[$slug] = $definition;
            }
        }
        return $catalog;
    }

    private function yaml(string $file): array
    {
        $data = Yaml::parseFile($file, Yaml::PARSE_OBJECT_FOR_MAP);
        $this->abortIf(! $data instanceof stdClass, "$file: expected a theme object");
        return $this->validate((array) $data, $file);
    }

    private function decode(string $json, string $source): stdClass
    {
        try {
            $data = json_decode($json, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new AbortMigration("$source: " . $error->getMessage(), previous: $error);
        }
        $this->abortIf(! $data instanceof stdClass, "$source: expected a JSON object");
        return $data;
    }

    private function validate(array $definition, string $source): array
    {
        foreach (['tokens', 'variants'] as $key) {
            $this->abortIf(! ($definition[$key] ?? null) instanceof stdClass, "$source: expected object $key");
            $definition[$key] = (array) $definition[$key];
        }
        $errors = $this->validator->errors($definition);
        $this->abortIf($errors !== [], "$source: invalid theme fields: " . implode(', ', array_keys($errors)));
        return $definition;
    }

    private function insert(string $slug, array $definition): void
    {
        $this->abortIf(! preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $slug), "Invalid theme slug: $slug");
        $this->addSql('INSERT INTO theme (id, slug, active, definition, version) VALUES (?, ?, TRUE, ?, 1)', [
            bin2hex(random_bytes(16)), $slug, json_encode(array_map(static fn ($map) => (object) $map, $definition),
                JSON_THROW_ON_ERROR),
        ]);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Export shared themes before reverting to YAML.');
    }
}
