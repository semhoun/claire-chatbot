<?php

declare(strict_types=1);

namespace App\Brain\AgentTrait;

use App\Services\Session\SessionInterface;
use Psr\Container\ContainerInterface;

trait Persona
{
    use Tools;

    /**
     * @param array{welcomes?:list<string>, instruction:string} $config
     */
    public function __construct(
        private readonly array $config,
        ContainerInterface $container,
        SessionInterface $session,
        ?string $threadId = null,
    ) {
        parent::__construct($container, $session, $threadId);
    }

    #[\Override]
    public function getOpeningText(): string
    {
        $welcomes = $this->config['welcomes'] ?? [];
        if ($welcomes === []) {
            return parent::getOpeningText();
        }

        return $welcomes[array_rand($welcomes)];
    }

    #[\Override]
    protected function instructions(): string
    {
        return $this->config['instruction'];
    }
}
