<?php

declare(strict_types=1);

namespace App\Services;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;

final class TelegramDelivery
{
    /** @return array{array<string, mixed>, array<string, array<string, mixed>>} */
    public static function columns(array $deliveries): array
    {
        $plan = $deliveries['_voice_plan'] ?? null;
        if (array_key_exists('_voice_plan', $deliveries)
            && (! is_array($plan) || ! is_string($plan['voice'] ?? null)
                || (isset($plan['emotion']) && ! is_string($plan['emotion']))
                || (isset($plan['maxChars']) && ! is_int($plan['maxChars']))
                || array_diff(array_keys($plan), ['voice', 'emotion', 'maxChars']) !== [])) {
            throw new InvalidArgumentException('Invalid Telegram voice plan');
        }
        unset($deliveries['_voice_plan']);
        $steps = [];
        foreach ($deliveries as $key => $step) {
            if (! is_string($key) || $key === '' || strlen($key) > 255 || $key === '_terminal'
                || ! is_array($step) || ! in_array($step['status'] ?? null, ['sending', 'uncertain', 'confirmed'], true)
                || (isset($step['attempts']) && (! is_int($step['attempts']) || $step['attempts'] < 0))
                || (isset($step['lastError']) && ! is_string($step['lastError']))
                || array_diff(array_keys($step), ['status', 'attempts', 'lastError']) !== []) {
                throw new InvalidArgumentException('Invalid Telegram delivery step');
            }
            $steps[$key] = [
                'status' => $step['status'],
                'attempts' => $step['attempts'] ?? null,
                'last_error' => $step['lastError'] ?? null,
            ];
        }
        $voice = [
            'voice' => $plan['voice'] ?? null,
            'voice_emotion' => $plan['emotion'] ?? null,
            'voice_max_chars' => $plan['maxChars'] ?? null,
        ];

        return [$voice, $steps];
    }

    /** @return array<string, array<string, mixed>> */
    public static function steps(Connection $connection, string $id): array
    {
        $steps = $connection->fetchAllAssociativeIndexed(
            'SELECT step_key, status, attempts, last_error FROM telegram_generation_delivery WHERE generation_id = ?',
            [$id],
        );
        foreach ($steps as $key => $step) {
            if ($step['attempts'] !== null) {
                $steps[$key]['attempts'] = (int) $step['attempts'];
            }
        }
        ksort($steps);
        return $steps;
    }

    public static function load(Connection $connection, array $row): array
    {
        $deliveries = [];
        if ($row['voice'] !== null) {
            $deliveries['_voice_plan'] = [
                'voice' => $row['voice'],
                'emotion' => $row['voice_emotion'],
                'maxChars' => $row['voice_max_chars'] === null ? null : (int) $row['voice_max_chars'],
            ];
        }
        foreach (self::steps($connection, $row['id']) as $key => $step) {
            $value = [];
            if ($step['attempts'] !== null) {
                $value['attempts'] = (int) $step['attempts'];
            }
            $value['status'] = $step['status'];
            if ($step['last_error'] !== null) {
                $value['lastError'] = $step['last_error'];
            }
            $deliveries[$key] = $value;
        }
        return $deliveries;
    }
}
