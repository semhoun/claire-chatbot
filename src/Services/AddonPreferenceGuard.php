<?php

declare(strict_types=1);

namespace App\Services;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use App\Entity\TelegramSession;
use App\Entity\User;

/** A stale JSON snapshot must not reintroduce a deleted selection on an unrelated save. */
final class AddonPreferenceGuard
{
    public function preUpdate(PreUpdateEventArgs $event): void
    {
        $entity = $event->getObject();
        if ($entity instanceof User) {
            [$field, $table, $column] = ['params', 'account', 'params'];
        } elseif ($entity instanceof TelegramSession) {
            [$field, $table, $column] = ['sessionData', 'telegram_session', 'session_data'];
        } else {
            return;
        }

        if (! $event->hasChangedField($field) || $event->getNewValue($field) === null) {
            return;
        }
        $old = json_decode($event->getOldValue($field) ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $new = json_decode($event->getNewValue($field), true, flags: JSON_THROW_ON_ERROR);
        // Use a current locking read, not an earlier InnoDB repeatable-read snapshot.
        $db = $event->getObjectManager()->getConnection();
        $id = [$entity->getId()];
        $sql = "SELECT $column FROM $table WHERE id = ?";
        if ($db->getDatabasePlatform() instanceof SQLitePlatform) {
            $db->executeStatement("UPDATE $table SET id = id WHERE id = ?", $id);
        } else {
            $sql .= ' FOR UPDATE';
        }
        $current = json_decode($db->fetchOne($sql, $id) ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        foreach (['brain_avatar', 'comfyui_workflow'] as $key) {
            if (($old[$key] ?? null) !== ($new[$key] ?? null)) {
                continue;
            }
            if (isset($current[$key])) {
                $new[$key] = $current[$key];
            } else {
                unset($new[$key]);
            }
        }

        if ($entity instanceof User) {
            $entity->setParams($new);
        } else {
            $entity->setSessionData($new);
        }
    }
}
