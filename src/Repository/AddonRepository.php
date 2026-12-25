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
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT * FROM addon WHERE family = ? AND active = 1 ORDER BY slug',
            [$family],
        );

        return array_column(array_map($this->decode(...), $rows), null, 'slug');
    }

    public function catalog(): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT * FROM addon ORDER BY family, slug',
        );

        return array_map($this->decode(...), $rows);
    }

    private function decode(array $row): array
    {
        $row['active'] = (bool) $row['active'];
        $row['version'] = (int) $row['version'];
        $row['definition'] = json_decode($row['definition'], true, flags: JSON_THROW_ON_ERROR);
        if ($row['family'] === 'brain') {
            $row['definition'] += ['type' => 'agent'];
        }

        return $row;
    }

    public function byId(string $id): ?array
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative('SELECT * FROM addon WHERE id = ?', [$id]);

        return $row === false ? null : $this->decode($row);
    }

    public function create(string $family, string $slug, bool $active, array $definition): array
    {
        $id = bin2hex(random_bytes(16));
        $row = compact('id', 'family', 'slug', 'active', 'definition') + ['version' => 1];
        $this->assign($family, $definition, static function (Connection $db) use ($row): void {
            $db->insert('addon', $row, ['active' => 'boolean', 'definition' => 'json']);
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

        return $this->assign($family, $definition, static fn (Connection $db): bool => $db->executeStatement(
            'UPDATE addon SET active = ?, definition = ?, version = version + 1 WHERE id = ? AND version = ?',
            [(int) $active, json_encode($definition, JSON_THROW_ON_ERROR), $id, $version],
        ) === 1);
    }

    private function assign(string $family, array $definition, callable $save): mixed
    {
        $db = $this->getEntityManager()->getConnection();
        // The implicit default cannot be retired. Only explicit assignments need a lock.
        if ($family !== 'brain' || ! array_key_exists('theme', $definition)) {
            return $save($db);
        }

        $slug = $definition['theme'];
        return $db->transactional(static function (Connection $db) use ($slug, $save): mixed {
            if (! is_string($slug)) {
                throw new DomainException('Slug de thème requis.');
            }
            $db->executeStatement('UPDATE theme SET version = version WHERE slug = ?', [$slug]);
            if ($db->fetchOne('SELECT slug FROM theme WHERE slug = ? AND active = 1', [$slug]) !== $slug) {
                throw new DomainException('Ce thème n’est plus disponible. Rechargez la liste.');
            }

            return $save($db);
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
            foreach (['account' => 'params', 'telegram_session' => 'session_data'] as $table => $column) {
                foreach ($db->iterateColumn("SELECT $column FROM $table WHERE $column IS NOT NULL") as $json) {
                    try {
                        $params = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
                    } catch (\JsonException) {
                        return "$table.$column illisible";
                    }
                    if (($params[$key] ?? null) === $row['slug']) {
                        return "$table.$column";
                    }
                }
            }

            $db->delete('addon', ['id' => $id, 'version' => $version]);
            return null;
        });
    }
}
