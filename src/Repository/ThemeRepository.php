<?php

declare(strict_types=1);

namespace App\Repository;

use JsonException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityRepository;
use App\Brain\BrainAvatar;
use App\Entity\Theme;

/** @extends EntityRepository<Theme> */
class ThemeRepository extends EntityRepository
{
    public const string CONFLICT = 'Ce thème a changé ou a été supprimé. Rechargez la liste.';

    /** @return array<string,array|null> Null identifies a malformed row to the registry. */
    public function active(): array
    {
        $db = $this->getEntityManager()->getConnection();
        $themes = [];
        $sql = 'SELECT slug, definition FROM theme WHERE active = 1 ORDER BY slug';
        foreach ($db->iterateKeyValue($sql) as $slug => $json) {
            $definition = $this->decode($json);
            $themes[$slug] = $definition === null ? null : array_map('get_object_vars', $definition);
        }

        return $themes;
    }

    private function decode(string $json): ?array
    {
        try {
            $definition = json_decode($json, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (! is_object($definition->tokens ?? null) || ! is_object($definition->variants ?? null)
            || count((array) $definition) !== 2) {
            return null;
        }

        return (array) $definition;
    }

    public function catalog(): array
    {
        $db = $this->getEntityManager()->getConnection();
        $usages = $this->usages($db);
        $themes = [];
        foreach ($db->iterateAssociative('SELECT * FROM theme ORDER BY slug') as $row) {
            $row['active'] = (bool) $row['active'];
            $row['version'] = (int) $row['version'];
            $row['definition'] = $this->decode($row['definition']);
            $row['usages'] = $usages[$row['slug']] ?? [];
            $themes[] = $row;
        }

        return $themes;
    }

    private function usages(Connection $db): array
    {
        $usages = [];
        $sql = "SELECT slug, active, definition FROM addon WHERE family = 'brain' ORDER BY slug";
        foreach ($db->iterateAssociative($sql) as $row) {
            $definition = json_decode($row['definition'], true, flags: JSON_THROW_ON_ERROR);
            $slug = $definition['theme'] ?? BrainAvatar::THEME;
            if (! is_string($slug)) {
                throw new JsonException('Référence de thème illisible.');
            }
            $usages[$slug][] = [
                'slug' => $row['slug'], 'active' => (bool) $row['active'], 'default' => ! isset($definition['theme']),
            ];
        }

        return $usages;
    }

    public function byId(string $id): ?array
    {
        $db = $this->getEntityManager()->getConnection();
        $row = $db->fetchAssociative('SELECT id, slug, version FROM theme WHERE id = ?', [$id]);
        if ($row === false) {
            return null;
        }
        $row['version'] = (int) $row['version'];

        return $row;
    }

    public function create(string $slug, bool $active, array $definition): array
    {
        $theme = new Theme($slug, $definition, $active);
        $row = get_object_vars($theme);
        $this->getEntityManager()->getConnection()->insert('theme', $row, [
            'active' => 'boolean', 'definition' => 'json',
        ]);

        return $row;
    }

    /** Null definition requests deletion. Return a conflict or null on success. */
    public function change(string $id, int $version, bool $active, ?array $definition): ?array
    {
        $db = $this->getEntityManager()->getConnection();
        return $db->transactional(function () use ($db, $id, $version, $active, $definition): ?array {
            // Acquire the writer lock before the first snapshot read, even on SQLite.
            $db->executeStatement('UPDATE theme SET version = version WHERE id = ?', [$id]);
            $row = $this->byId($id);
            if ($row === null || $row['version'] !== $version) {
                return ['message' => self::CONFLICT];
            }
            if (! $active || $definition === null) {
                try {
                    $usages = $this->usages($db)[$row['slug']] ?? [];
                } catch (JsonException) {
                    return ['message' => 'Impossible de vérifier les usages : assistant illisible.'];
                }
                if ($row['slug'] === BrainAvatar::THEME) {
                    return ['message' => 'Le thème par défaut doit rester actif.', 'usages' => $usages];
                }
                if ($usages !== []) {
                    $agents = implode(', ', array_column($usages, 'slug'));
                    return ['message' => "Réaffectez ces assistants : $agents.", 'usages' => $usages];
                }
            }

            if ($definition === null) {
                $db->delete('theme', compact('id', 'version'));
            } else {
                $db->update('theme', [
                    'active' => $active, 'definition' => Theme::sections($definition), 'version' => $version + 1,
                ], compact('id', 'version'), ['active' => 'boolean', 'definition' => 'json']);
            }

            return null;
        });
    }
}
