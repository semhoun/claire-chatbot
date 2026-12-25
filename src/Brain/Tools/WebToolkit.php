<?php

declare(strict_types=1);

namespace App\Brain\Tools;

use NeuronAI\Tools\Tool;
use NeuronAI\Tools\Toolkits\AbstractToolkit;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * @method static static make(string $searxngUrl, LoggerInterface $logger = new NullLogger())
 */
class WebToolkit extends AbstractToolkit
{
    public function __construct(
        private readonly string $searxngUrl,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @return array<Tool>
     */
    public function provide(): array
    {
        return [
            new WebUrlReader(logger: $this->logger),
            new WebSearch($this->searxngUrl, logger: $this->logger),
        ];
    }
}
