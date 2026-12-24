<?php

declare(strict_types=1);

use App\Brain\LongTermMemory;
use App\Services\Audio\AudioServiceInterface;
use App\Services\ComfyUIWorkflowRegistry;
use App\Services\Env;

$jwtSecret = Env::getSecret(
    'SESSION_JWT_SECRET',
    disallowedValues: [
        'changeme00changeme00changeme00changeme00changeme00changeme00',
    ],
);

$baseUrl = (string) Env::get('BASE_URL', '');
$parts = parse_url($baseUrl);
if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])
    || ! in_array($parts['scheme'], ['http', 'https'], true)
    || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
    throw new InvalidArgumentException('BASE_URL must be an explicit canonical HTTP URL.');
}
$origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
$refreshBeforeExpire = (int) Env::get('SESSION_REFRESH_BEFORE_EXPIRE', 3600);
if ($refreshBeforeExpire < 1 || $refreshBeforeExpire > 86400) {
    throw new InvalidArgumentException('SESSION_REFRESH_BEFORE_EXPIRE must be between 1 and 86400 seconds.');
}
$refreshMinInterval = (int) Env::get('SESSION_REFRESH_MIN_INTERVAL', 30);
if ($refreshMinInterval < 1 || $refreshMinInterval > 3600) {
    throw new InvalidArgumentException('SESSION_REFRESH_MIN_INTERVAL must be between 1 and 3600 seconds.');
}

return [
    // JWT signing (REQUIRED)
    'jwt' => [
        'secret' => $jwtSecret,
    ],

    'canonical_origin' => $origin,
    'namespace' => 'claire-http-v2-' . substr(hash('sha256', rtrim($baseUrl, '/')), 0, 16),
    'issuer' => 'claire-session-v2',
    'audience' => 'claire-http-session-v2',
    'idle_lifetime' => 86400,
    'absolute_lifetime' => 604800,
    'lifetime' => 86400,
    // Refresh margins in seconds
    'refresh_before_expire' => $refreshBeforeExpire,
    'refresh_min_interval' => $refreshMinInterval,

    'defaultParams' => [
        'brain_avatar' => trim((string) Env::get('DEFAULT_BRAIN', 'claire')),
        'layout_mode' => 'full',
        LongTermMemory::SESSION_KEY => false,
        'semantic_memory_enabled' => false,
        ComfyUIWorkflowRegistry::SESSION_KEY => null,
        AudioServiceInterface::ENABLED_SESSION_KEY => false,
        AudioServiceInterface::AUTO_GENERATE_SESSION_KEY => false,
        AudioServiceInterface::DICTATION_MODE_SESSION_KEY => 'review',
    ],
];
