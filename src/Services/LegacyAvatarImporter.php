<?php

declare(strict_types=1);

namespace App\Services;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final readonly class LegacyAvatarImporter
{
    // Exact data URI in Version20261223220100, not the decoded or normalized SVG.
    private const string BUNDLED_SVG = 'a533dabf5c5c03907d346e79aa6721b235e72f6a260a4b35a431649bbb38060d';

    public function __construct(
        private Connection $db,
        private AvatarLibrary $library,
        private RagUrlFetcher $fetcher,
        private string $thanosPngBase64,
    ) {
    }

    public function run(callable $report): void
    {
        $imported = 0;
        $failed = 0;
        $downloads = [];
        // Snapshot only IDs: buffered database drivers would otherwise hold all images in memory.
        $ids = $this->db->fetchFirstColumn('SELECT addon_id FROM avatar_import_pending ORDER BY addon_id');
        foreach ($ids as $id) {
            $row = $this->db->fetchAssociative(<<<'SQL'
                SELECT a.slug, a.version, p.source FROM avatar_import_pending p JOIN addon a ON a.id = p.addon_id
                WHERE a.id = ? AND a.family = 'brain'
                SQL, [$id]);
            if (! $row) {
                continue;
            }
            $slug = $row['slug'];
            $source = $row['source'];
            if (preg_match('~^https?://~i', $source)) {
                $key = hash('sha256', $source);
                $result = $downloads[$key] ??= $this->import($source, $slug, true);
            } else {
                $result = $this->import($source, $slug, false);
            }
            $error = $result['error'] ?? null;
            if ($error === null) {
                try {
                    if (! $this->library->exists($result['id'])) {
                        $error = 'stored image missing or corrupt';
                    } elseif (! $this->associate($id, (int) $row['version'], $result['id'])) {
                        $error = 'version conflict; agent left unchanged';
                    }
                } catch (Throwable) {
                    $error = 'could not associate portrait';
                }
            }
            if ($error !== null) {
                ++$failed;
                $report("{$slug}: {$error}", true);
                continue;
            }
            ++$imported;
            if ($result['gif']) {
                $report("{$slug}: GIF converted to static PNG (first frame only; animation lost)", true);
            }
        }
        $remaining = $this->db->fetchOne('SELECT COUNT(*) FROM avatar_import_pending');
        $report("Imported: {$imported}; failed: {$failed}; pending: {$remaining}", $failed > 0);
    }

    /** @return array{id:string,gif:bool}|array{error:string} */
    private function import(string $source, string $slug, bool $remote): array
    {
        if ($remote) {
            try {
                $bytes = $this->fetcher->fetchAvatar($source);
            } catch (Throwable) {
                return ['error' => 'download failed or refused'];
            }
        } elseif (hash('sha256', $source) === self::BUNDLED_SVG) {
            $bytes = base64_decode($this->thanosPngBase64, true);
            if ($bytes === false) {
                return ['error' => 'bundled PNG unavailable'];
            }
        } elseif (preg_match('~^data:image/(?:png|jpeg|gif|webp);base64,~i', $source, $match)) {
            $bytes = base64_decode(substr($source, strlen($match[0])), true);
            if ($bytes === false) {
                return ['error' => 'invalid base64'];
            }
        } else {
            return ['error' => 'unsupported source format'];
        }

        try {
            $avatar = $this->library->import($bytes, $slug, true);
            return ['id' => $avatar['id'], 'gif' => str_starts_with($bytes, 'GIF8')];
        } catch (InvalidArgumentException) {
            return ['error' => 'invalid or unsupported image'];
        } catch (Throwable) {
            return ['error' => 'could not store or verify portrait'];
        }
    }

    private function associate(string $id, int $version, string $avatarId): bool
    {
        return $this->db->transactional(static function (Connection $db) use ($id, $version, $avatarId): bool {
            $changed = $db->executeStatement(<<<'SQL'
                UPDATE addon SET avatar_id = ?, version = version + 1
                WHERE id = ? AND version = ? AND avatar_id IS NULL AND family = 'brain'
                  AND EXISTS (SELECT 1 FROM avatar WHERE id = ?)
                SQL, [$avatarId, $id, $version, $avatarId]);
            if ($changed !== 1) {
                return false;
            }
            if ($db->delete('avatar_import_pending', ['addon_id' => $id]) !== 1) {
                throw new RuntimeException('Pending source disappeared.');
            }
            return true;
        });
    }
}
