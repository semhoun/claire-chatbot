<?php

declare(strict_types=1);

namespace App\Repository;

use DomainException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityRepository;
use App\Entity\Addon;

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
        return array_values($this->rows('1 = 1'));
    }

    public function byId(string $id): ?array
    {
        return $this->rows('a.id = ?', [$id])[$id] ?? null;
    }

    private function rows(string $where, array $params = []): array
    {
        $db = $this->getEntityManager()->getConnection();
        $sql = <<<SQL
            SELECT a.*, t.slug AS theme, w.message
            FROM addon a LEFT JOIN theme t ON t.id = a.theme_id
            LEFT JOIN addon_welcome w ON w.addon_id = a.id
            WHERE $where ORDER BY a.family, a.slug, w.ordinal
            SQL;
        $rows = [];
        foreach ($db->iterateAssociative($sql, $params) as $row) {
            $id = $row['id'];
            if (! isset($rows[$id])) {
                $definition = $row['family'] === 'workflow'
                    ? ['label' => $row['label'], 'workflow' => $row['workflow']]
                    : array_filter([
                        'type' => $row['brain_type'], 'name' => $row['name'], 'description' => $row['description'],
                        'avatar' => $row['avatar'], 'instruction' => $row['instruction'], 'theme' => $row['theme'],
                        'welcomes' => [],
                    ], static fn (mixed $value): bool => $value !== null);
                $rows[$id] = [
                    'id' => $id, 'family' => $row['family'], 'slug' => $row['slug'],
                    'active' => (bool) $row['active'], 'version' => (int) $row['version'], 'definition' => $definition,
                ];
            }
            if ($row['message'] !== null) {
                $rows[$id]['definition']['welcomes'][] = $row['message'];
            }
        }

        return $rows;
    }

    public function create(string $family, string $slug, bool $active, array $definition): array
    {
        $id = bin2hex(random_bytes(16));
        $row = compact('id', 'family', 'slug', 'active', 'definition') + ['version' => 1];
        $db = $this->getEntityManager()->getConnection();
        $db->transactional(function () use ($db, $id, $family, $slug, $active, $definition): void {
            $data = compact('id', 'family', 'slug', 'active') + ['version' => 1];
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
            if ($db->update('addon', $data, compact('id', 'version'), ['active' => 'boolean']) !== 1) {
                return false;
            }
            if ($family === 'brain') {
                $db->delete('addon_welcome', ['addon_id' => $id]);
                $this->insertWelcomes($db, $id, $definition['welcomes'] ?? []);
            }
            return true;
        });
    }

    private function fields(Connection $db, string $family, array $definition): array
    {
        if ($family === 'workflow') {
            return ['label' => $definition['label'], 'workflow' => $definition['workflow']];
        }

        $themeId = null;
        if (array_key_exists('theme', $definition)) {
            $slug = $definition['theme'];
            if (! is_string($slug)) {
                throw new DomainException('Slug de thème requis.');
            }
            $db->executeStatement('UPDATE theme SET version = version WHERE slug = ?', [$slug]);
            $theme = $db->fetchAssociative('SELECT id, slug FROM theme WHERE slug = ? AND active = TRUE', [$slug]);
            if ($theme === false || $theme['slug'] !== $slug) {
                throw new DomainException('Ce thème n’est plus disponible. Rechargez la liste.');
            }
            $themeId = $theme['id'];
        }

        return [
            'brain_type' => $definition['type'] ?? 'agent', 'name' => $definition['name'] ?? null,
            'description' => $definition['description'] ?? null, 'avatar' => $definition['avatar'] ?? null,
            'instruction' => $definition['instruction'] ?? null, 'theme_id' => $themeId,
        ];
    }

    private function insertWelcomes(Connection $db, string $id, array $welcomes): void
    {
        foreach ($welcomes as $ordinal => $message) {
            $db->insert('addon_welcome', ['addon_id' => $id, 'ordinal' => $ordinal, 'message' => $message]);
        }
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
                if ($db->fetchOne("SELECT 1 FROM $table WHERE $key = ? LIMIT 1", [$row['slug']])) {
                    return "$table.$key";
                }
            }

            // SQLite connections may have foreign key enforcement disabled.
            $db->delete('addon_welcome', ['addon_id' => $id]);
            $db->delete('addon', ['id' => $id, 'version' => $version]);
            return null;
        });
    }
}
