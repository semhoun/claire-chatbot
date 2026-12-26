<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Agent;
use App\Brain\BrainRegistry;
use App\Brain\RagBrain;
use App\Services\Session\InMemorySession;

final readonly class QueuedAddons
{
    public function __construct(
        private BrainRegistry $brains,
        private ComfyUIWorkflowRegistry $workflows,
        private Settings $settings,
    ) {
    }

    /**
     * @param array<string, mixed> $session
     *
     * @return array{brain:string, brainId:string, workflow:?string, workflowId:?string}
     */
    public function capture(array $session): array
    {
        $brain = $session['brain_avatar'] ?? '';
        if ($brain === '') {
            $brain = $this->settings->get('session.defaultParams.brain_avatar');
        }

        $brainId = is_string($brain) ? $this->brains->instanceId($brain) : null;
        if ($brainId === null) {
            throw new AddonUnavailable(AddonUnavailable::MESSAGE);
        }
        $workflow = null;
        $workflowId = null;
        if ($this->workflows->isEnabled()) {
            $workflow = $session[ComfyUIWorkflowRegistry::SESSION_KEY] ?? '';
            if ($workflow === '') {
                $workflow = $this->workflows->getDefaultSlug();
            }

            $workflowId = is_string($workflow) ? $this->workflows->instanceId($workflow) : null;
            if ($workflow !== null && $workflowId === null) {
                throw new AddonUnavailable(AddonUnavailable::MESSAGE);
            }
        }

        return ['brain' => $brain, 'brainId' => $brainId, 'workflow' => $workflow, 'workflowId' => $workflowId];
    }

    /** @param array<string, mixed> $selection */
    public function checkMediaSelection(array $selection): void
    {
        if (! isset($selection['brain'], $selection['brainId'])
            || $this->brains->instanceId($selection['brain']) !== $selection['brainId']
            || (isset($selection['workflow']) && (! isset($selection['workflowId'])
                || $this->workflows->instanceId($selection['workflow']) !== $selection['workflowId']))) {
            throw new AddonUnavailable(AddonUnavailable::MESSAGE);
        }
    }

    /** @param array<string, mixed> $selection */
    public function load(array $selection, InMemorySession $session, string $threadId): Agent|RagBrain
    {
        // Never reconstruct missing queue identities from the current defaults or live preferences.
        if (! is_string($selection['brain'] ?? null) || ! is_string($selection['brainId'] ?? null)
            || (isset($selection['workflowId']) && ! isset($selection['workflow']))
            || (isset($selection['workflow']) && (! is_string($selection['workflow'])
                || ! is_string($selection['workflowId'] ?? null)))) {
            throw new AddonUnavailable(AddonUnavailable::MESSAGE);
        }

        try {
            $session->set('brain_avatar', $selection['brain']);
            $session->set(ComfyUIWorkflowRegistry::SESSION_KEY, $selection['workflow'] ?? null);
            if (isset($selection['workflow'])) {
                $session->workflow = $this->workflows->getWorkflow($selection['workflow'], $selection['workflowId']);
            }

            return $this->brains->get($selection['brain'], $session, $threadId, $selection['brainId']);
        } catch (\InvalidArgumentException $error) {
            throw new AddonUnavailable(AddonUnavailable::MESSAGE, previous: $error);
        }
    }
}
