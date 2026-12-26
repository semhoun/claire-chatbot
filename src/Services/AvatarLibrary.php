<?php

declare(strict_types=1);

namespace App\Services;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final readonly class AvatarLibrary
{
    public const int MAX_BYTES = 1_048_576;
    private const array TYPES = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP];
    private const string ID = '/^[0-9a-f]{32}$/D';
    private string $directory;

    public function __construct(private Connection $db, ?string $dataPath = null)
    {
        $this->directory = ($dataPath ?? Settings::getDataPath()) . '/avatars';
    }

    /** @return array{id:string,name:string,width:int,height:int,usageCount:int,activeCount:int} */
    public function import(string $bytes, string $name, bool $legacy = false): array
    {
        [$image, $mime, $width, $height] = $this->encode($bytes, $legacy);
        $fingerprint = hash('sha256', $image);
        $existing = $this->catalog($fingerprint)[0] ?? null;
        if ($existing !== null) {
            return $this->verified($existing, $image);
        }

        $id = bin2hex(random_bytes(16));
        $name = pathinfo(str_replace('\\', '/', $name), PATHINFO_FILENAME);
        $name = mb_substr(trim(preg_replace('/\p{C}/u', '', $name) ?? ''), 0, 255);
        if ($name === '') {
            $name = 'Avatar';
        }
        if (! is_dir($this->directory) && ! @mkdir($this->directory, 0750, true) && ! is_dir($this->directory)) {
            throw new RuntimeException('Répertoire des avatars inaccessible.');
        }
        $path = $this->directory . '/' . $id;
        $temporary = $path . '.tmp';
        $inserted = false;
        try {
            if (@file_put_contents($temporary, $image) !== strlen($image) || ! @rename($temporary, $path)) {
                throw new RuntimeException('Écriture de l’avatar impossible.');
            }
            $avatar = ['id' => $id, 'name' => $name, 'width' => $width, 'height' => $height];
            $result = $this->verified($avatar + [
                'usageCount' => 0, 'activeCount' => 0,
            ], $image);
            $this->db->insert('avatar', $avatar + [
                'fingerprint' => $fingerprint,
                'mime' => $mime,
                'size_bytes' => strlen($image),
            ]);
            $inserted = true;
            return $result;
        } catch (UniqueConstraintViolationException $e) {
            // A concurrent import committed first. Only keep its file.
            return $this->verified($this->catalog($fingerprint)[0] ?? throw $e, $image);
        } finally {
            if (! $inserted) {
                @unlink($temporary);
                @unlink($path);
            }
        }
    }

    public function catalog(?string $fingerprint = null): array
    {
        $filter = $fingerprint === null ? '' : 'WHERE v.fingerprint = ?';
        $rows = $this->db->fetchAllAssociative(<<<SQL
            SELECT v.id, v.name, v.width, v.height, COUNT(a.avatar_id) AS usage_count,
                COUNT(CASE WHEN a.active = TRUE AND a.family = 'brain' THEN 1 END) AS active_count
            FROM avatar v LEFT JOIN addon a ON a.avatar_id = v.id
            {$filter}
            GROUP BY v.id, v.name, v.width, v.height ORDER BY v.name, v.id
            SQL, $fingerprint === null ? [] : [$fingerprint]);
        return array_map(static fn (array $row): array => [
            'id' => $row['id'], 'name' => $row['name'],
            'width' => (int) $row['width'], 'height' => (int) $row['height'],
            'usageCount' => (int) $row['usage_count'], 'activeCount' => (int) $row['active_count'],
        ], $rows);
    }

    public function exists(string $id): bool
    {
        return $this->read($id, true) !== null;
    }

    /** @return array{bytes:string,mime:string}|null */
    public function read(string $id, bool $admin = false): ?array
    {
        if (! preg_match(self::ID, $id)) {
            return null;
        }
        $query = 'SELECT mime, fingerprint, size_bytes FROM avatar WHERE id = ?';
        if (! $admin) {
            $query .= " AND EXISTS (SELECT 1 FROM addon
                WHERE avatar_id = avatar.id AND family = 'brain' AND active = TRUE)";
        }
        $row = $this->db->fetchAssociative($query, [$id]);
        if (! $row || ! in_array($row['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return null;
        }
        $bytes = @file_get_contents($this->directory . '/' . $id, length: (int) $row['size_bytes'] + 1);
        if (! $bytes || strlen($bytes) !== (int) $row['size_bytes'] || hash('sha256', $bytes) !== $row['fingerprint']) {
            return null;
        }
        return ['bytes' => $bytes, 'mime' => $row['mime']];
    }

    public function delete(string $id): bool
    {
        if ($this->db->isTransactionActive()) {
            throw new LogicException('Cannot unlink an avatar before the outer commit.');
        }
        if (! preg_match(self::ID, $id)) {
            return false;
        }
        try {
            $deleted = $this->db->executeStatement(
                'DELETE FROM avatar WHERE id = ? AND NOT EXISTS (SELECT 1 FROM addon WHERE avatar_id = ?)',
                [$id, $id],
            );
        } catch (ForeignKeyConstraintViolationException) {
            return false;
        }
        if ($deleted !== 1) {
            return false;
        }
        $path = $this->directory . '/' . $id;
        if (! @unlink($path) && is_file($path)) {
            throw new RuntimeException('Suppression du fichier impossible.');
        }
        return true;
    }

    private function verified(array $avatar, string $image): array
    {
        if (! preg_match(self::ID, $avatar['id'])
            || @file_get_contents($this->directory . '/' . $avatar['id'], length: strlen($image) + 1) !== $image) {
            throw new RuntimeException('Avatar absent ou endommagé.');
        }
        return $avatar;
    }

    /** @return array{string,string,int,int} */
    private function encode(string $bytes, bool $legacy): array
    {
        if (strlen($bytes) > self::MAX_BYTES * ($legacy ? 5 : 1)) {
            throw new InvalidArgumentException('Image trop volumineuse.');
        }
        $info = @getimagesizefromstring($bytes);
        if (! $info || (! in_array($info[2], self::TYPES, true) && (! $legacy || $info[2] !== IMAGETYPE_GIF))) {
            throw new InvalidArgumentException('Fichier PNG, JPEG ou WebP attendu.');
        }
        [$w, $h, $type] = $info;
        if ($w < 1 || $h < 1 || $w * $h > 16_000_000) {
            throw new InvalidArgumentException('Dimensions invalides (16 mégapixels maximum).');
        }
        $source = @imagecreatefromstring($bytes);
        if (! $source) {
            throw new InvalidArgumentException('Image illisible.');
        }
        $scale = min(1, 512 / max($w, $h));
        $width = max(1, (int) round($w * $scale));
        $height = max(1, (int) round($h * $scale));
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagecopyresampled($image, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));
        ob_start();
        try {
            $ok = match ($type) {
                IMAGETYPE_JPEG => imagejpeg($image, null, 90),
                IMAGETYPE_WEBP => imagewebp($image, null, 90),
                default => imagepng($image),
            };
            $encoded = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (! $ok || ! $encoded || ! @imagecreatefromstring($encoded)) {
            throw new RuntimeException('Encodage de l’avatar impossible.');
        }
        return [$encoded, $type === IMAGETYPE_GIF ? 'image/png' : $info['mime'], $width, $height];
    }
}
