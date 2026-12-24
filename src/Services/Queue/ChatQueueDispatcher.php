<?php

declare(strict_types=1);

namespace App\Services\Queue;

use App\Job\Web\NewMessageJob;
use App\Job\Web\StartThreadJob;
use App\Services\QueuedAddons;

final readonly class ChatQueueDispatcher implements QueueDispatcherInterface
{
    public function __construct(private QueueBackendInterface $backend, private QueuedAddons $addons)
    {
    }

    public function dispatch(string $jobClass, array $payload, string $queue): string
    {
        if (in_array($jobClass, [NewMessageJob::class, StartThreadJob::class], true)) {
            $payload['addons'] = $this->addons->capture($payload['session']);
        }

        return $this->backend->dispatch($jobClass, $payload, $queue);
    }
}
