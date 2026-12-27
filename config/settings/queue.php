<?php

declare(strict_types=1);

use App\Services\Env;

return [
    'defaultQueue' => 'shared',
    'activeRetentionSeconds' => Env::get('QUEUE_ACTIVE_RETENTION_SECONDS', 172800),
    'deadRetentionSeconds' => Env::get('QUEUE_DEAD_RETENTION_SECONDS', 604800),
    'chatSubmissionSeconds' => Env::get('QUEUE_CHAT_SUBMISSION_SECONDS', 172800),
    'deduplicationSeconds' => Env::get('QUEUE_DEDUPLICATION_SECONDS', 604800),
    'worker' => [
        'timeout' => Env::get('QUEUE_WORKER_TIMEOUT', 5),
        'maxJobs' => Env::get('QUEUE_WORKER_MAX_JOBS', 256),
        'maxTime' => Env::get('QUEUE_WORKER_MAX_TIME', 3600),
    ],
];
