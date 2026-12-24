<?php

declare(strict_types=1);

namespace App\Services;

use App\Repository\AddonRepository;
use InvalidArgumentException;

final readonly class ComfyUIWorkflowRegistry
{
    public const string SESSION_KEY = 'comfyui_workflow';

    public function __construct(
        private Settings $settings,
        private AddonRepository $addons,
    ) {
    }

    /** @return list<array{slug:string, label:string}> */
    public function list(): array
    {
        $workflows = [];
        foreach ($this->active() as $slug => $row) {
            $workflows[] = ['slug' => $slug, 'label' => $row['definition']['label']];
        }

        return $workflows;
    }

    public function has(string $slug): bool
    {
        return $this->instanceId($slug) !== null;
    }

    public function instanceId(string $slug): ?string
    {
        return $this->active()[$slug]['id'] ?? null;
    }

    /** @return array{label:string, workflow:string} */
    public function getMeta(string $slug, ?string $instanceId = null): array
    {
        $row = $this->active()[$slug] ?? null;
        if ($row === null || ($instanceId !== null && $row['id'] !== $instanceId)) {
            throw new InvalidArgumentException('Workflow ComfyUI inconnu: ' . $slug);
        }

        return $row['definition'];
    }

    public function getWorkflow(string $slug, ?string $instanceId = null): string
    {
        return $this->getMeta($slug, $instanceId)['workflow'];
    }

    public function getDefaultSlug(): ?string
    {
        $workflows = $this->active();
        if ($workflows === []) {
            return null;
        }

        $configured = trim((string) $this->settings->get('tools.comfyui.default_workflow'));
        return isset($workflows[$configured]) ? $configured : array_key_first($workflows);
    }

    public function isEnabled(): bool
    {
        return $this->settings->get('tools.comfyui.enabled') === true;
    }

    private function active(): array
    {
        return $this->isEnabled() ? $this->addons->active('workflow') : [];
    }
}
