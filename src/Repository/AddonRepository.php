<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Addon;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityRepository;

/** @extends EntityRepository<Addon> */
class AddonRepository extends EntityRepository
{
    // Scalar reads deliberately bypass the identity map in long-lived workers.
    public function active(string $family): array
    {
        return array_column($this->rows('a.family = ? AND a.active = TRUE', [$family]), null, 'slug');
    }

    public function catalog(): array
    {
        return array_values($this->rows('1 = 1', catalog: true));
    }

    public function byId(string $id): ?array
    {
        return $this->rows('a.id = ?', [$id])[$id] ?? null;
    }

    public function create(string $family, string $slug, bool $active, array $definition): array
    {
        $id = bin2hex(random_bytes(16));
        if ($family === 'brain') {
            $definition += ['avatarId' => null];
        }
        $row = [
            'id' => $id, 'family' => $family, 'slug' => $slug,
            'active' => $active, 'definition' => $definition, 'version' => 1,
        ];
        $db = $this->getEntityManager()->getConnection();
        $db->transactional(function () use ($db, $id, $family, $slug, $active, $definition): void {
            $data = ['id' => $id, 'family' => $family, 'slug' => $slug, 'active' => $active, 'version' => 1];
            $db->insert('addon', $data + $this->fields($db, $family, $definition), ['active' => 'boolean']);
            $this->insertWelcomes($db, $id, $definition['welcomes'] ?? []);
        });

        return $row;
    }

    public function revise(string $id, int $version, bool $active, array $definition): bool
    {
        $db = $this->getEntityManager()->getConnection();
        $family = $db->fetchOne('SELECT family FROM addon WHERE id = ?', [$id]);
        if ($family === false) {
            return false;
        }

        return $db->transactional(function () use ($db, $family, $definition, $active, $id, $version): bool {
            $data = ['active' => $active, 'version' => $version + 1] + $this->fields($db, $family, $definition);
            if ($db->update('addon', $data, ['id' => $id, 'version' => $version], ['active' => 'boolean']) !== 1) {
                return false;
            }
            if ($family === 'brain') {
                if (array_key_exists('avatarId', $definition)) {
                    $db->delete('avatar_import_pending', ['addon_id' => $id]);
                }
                $db->delete('addon_welcome', ['addon_id' => $id]);
                $this->insertWelcomes($db, $id, $definition['welcomes'] ?? []);
            }
            return true;
        });
    }

    /** Lock before the first consistent read, including on SQLite (deferred transactions). */
    public static function selectActive(Connection $db, string $instanceId, callable $save): bool
    {
        return $db->transactional(static function () use ($db, $instanceId, $save): bool {
            $db->executeStatement('UPDATE addon SET version = version WHERE id = ?', [$instanceId]);
            if (! $db->fetchOne('SELECT active FROM addon WHERE id = ?', [$instanceId])) {
                return false;
            }

            $save();
            return true;
        });
    }

    /** Returns the category blocking removal, or null on success. */
    public function removeUnused(string $id, int $version): ?string
    {
        $db = $this->getEntityManager()->getConnection();
        return $db->transactional(function () use ($db, $id, $version): ?string {
            $db->executeStatement('UPDATE addon SET version = version WHERE id = ?', [$id]);
            $row = $this->byId($id);
            if ($row === null || $row['version'] !== $version) {
                return 'version modifiée';
            }

            $key = $row['family'] === 'brain' ? 'brain_avatar' : 'comfyui_workflow';
            foreach (['account_preference', 'telegram_session'] as $table) {
                if ($db->fetchOne("SELECT 1 FROM {$table} WHERE {$key} = ? LIMIT 1", [$row['slug']])) {
                    return "{$table}.{$key}";
                }
            }

            // SQLite connections may have foreign key enforcement disabled.
            $db->delete('avatar_import_pending', ['addon_id' => $id]);
            $db->delete('addon_welcome', ['addon_id' => $id]);
            $db->delete('addon', ['id' => $id, 'version' => $version]);
            return null;
        });
    }

    private function rows(string $where, array $params = [], bool $catalog = false): array
    {
        $db = $this->getEntityManager()->getConnection();
        $pending = $catalog ? ', p.addon_id AS pending_id' : '';
        $join = $catalog ? 'LEFT JOIN avatar_import_pending p ON p.addon_id = a.id' : '';
        $sql = <<<SQL
            SELECT a.id, a.family, a.slug, a.active, a.version, a.label, a.workflow, a.brain_type,
                   a.name, a.description, a.avatar_id, a.instruction, t.slug AS theme, w.message {$pending}
            FROM addon a LEFT JOIN theme t ON t.id = a.theme_id
            LEFT JOIN addon_welcome w ON w.addon_id = a.id
            {$join}
            WHERE {$where} ORDER BY a.family, a.slug, w.ordinal
            SQL;
        $rows = [];
        foreach ($db->iterateAssociative($sql, $params) as $row) {
            $id = $row['id'];
            if (! isset($rows[$id])) {
                $definition = $row['family'] === 'workflow'
                    ? ['label' => $row['label'], 'workflow' => $row['workflow']]
                    : array_filter([
                        'type' => $row['brain_type'], 'name' => $row['name'], 'description' => $row['description'],
                        'instruction' => $row['instruction'], 'theme' => $row['theme'],
                        'welcomes' => [],
                    ], static fn (mixed $value): bool => $value !== null) + ['avatarId' => $row['avatar_id']];
                $rows[$id] = [
                    'id' => $id, 'family' => $row['family'], 'slug' => $row['slug'],
                    'active' => (bool) $row['active'], 'version' => (int) $row['version'], 'definition' => $definition,
                ];
                if ($catalog) {
                    $rows[$id]['avatarImportPending'] = $row['pending_id'] !== null;
                }
            }
            if ($row['message'] !== null) {
                $rows[$id]['definition']['welcomes'][] = $row['message'];
            }
        }

        return $rows;
    }

    private function fields(Connection $db, string $family, array $definition): array
    {
        if (array_key_exists('avatar', $definition)) {
            throw new AddonFieldConflict('avatarId', 'Choisissez un portrait de la bibliothèque.');
        }
        if ($family === 'workflow') {
            return ['label' => $definition['label'], 'workflow' => $definition['workflow']];
        }

        $portrait = [];
        if (array_key_exists('avatarId', $definition)) {
            $id = $definition['avatarId'];
            if ($id !== null) {
                // Serialize with deletion before the first consistent read, even without SQLite FKs.
                if (! is_string($id) || ! preg_match('/^[a-f0-9]{32}$/D', $id)) {
                    throw new AddonFieldConflict('avatarId', 'Identifiant de portrait invalide.');
                }
                $db->executeStatement('UPDATE avatar SET name = name WHERE id = ?', [$id]);
                if (! $db->fetchOne('SELECT 1 FROM avatar WHERE id = ?', [$id])) {
                    throw new AddonFieldConflict('avatarId', 'Ce portrait n’est plus disponible. Rechargez la liste.');
                }
            }
            $portrait['avatar_id'] = $id;
        }

        $themeId = null;
        if (array_key_exists('theme', $definition)) {
            $slug = $definition['theme'];
            if (! is_string($slug)) {
                throw new AddonFieldConflict('theme', 'Slug de thème requis.');
            }
            $db->executeStatement('UPDATE theme SET version = version WHERE slug = ?', [$slug]);
            $theme = $db->fetchAssociative('SELECT id, slug FROM theme WHERE slug = ? AND active = TRUE', [$slug]);
            if ($theme === false || $theme['slug'] !== $slug) {
                throw new AddonFieldConflict('theme', 'Ce thème n’est plus disponible. Rechargez la liste.');
            }
            $themeId = $theme['id'];
        }

        return $portrait + [
            'brain_type' => $definition['type'] ?? 'agent', 'name' => $definition['name'] ?? null,
            'description' => $definition['description'] ?? null,
            'instruction' => $definition['instruction'] ?? null, 'theme_id' => $themeId,
        ];
    }

    private function insertWelcomes(Connection $db, string $id, array $welcomes): void
    {
        foreach ($welcomes as $ordinal => $message) {
            $db->insert('addon_welcome', ['addon_id' => $id, 'ordinal' => $ordinal, 'message' => $message]);
        }
    }
}
