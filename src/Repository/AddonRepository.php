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
        $this->getEntityManager()->getConnection()->insert('addon', $row, [
            'active' => 'boolean',
            'definition' => 'json',
        ]);

        return $row;
    }

    public function revise(string $id, int $version, bool $active, array $definition): bool
    {
        return $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE addon SET active = ?, definition = ?, version = version + 1 WHERE id = ? AND version = ?',
            [(int) $active, json_encode($definition, JSON_THROW_ON_ERROR), $id, $version],
        ) === 1;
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
