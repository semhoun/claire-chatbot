<?php

declare(strict_types=1);

namespace App\Test\Support;

use App\Brain\Agent;
use App\Brain\BrainRegistry;
use App\Repository\AddonRepository;
use App\Services\Session\SessionInterface;
use App\Services\Settings;
use Psr\Container\ContainerInterface;

require_once __DIR__ . '/FixtureThemes.php';

/** Use real addon resolution and pin checks, but a deterministic agent for job execution. */
final readonly class FixtureBrainRegistry extends BrainRegistry
{
    /** @param class-string<Agent> $agentClass */
    public function __construct(
        Settings $settings,
        private ContainerInterface $testContainer,
        AddonRepository $addons,
        private string $agentClass,
    ) {
        parent::__construct($settings, $testContainer, FixtureThemes::registry(), $addons);
    }

    #[\Override]
    public function get(
        string $slug,
        SessionInterface $session,
        ?string $threadId = null,
        ?string $instanceId = null,
    ): Agent {
        $this->getMeta($slug, $instanceId);
        return new $this->agentClass($this->testContainer, $session, $threadId);
    }
}
