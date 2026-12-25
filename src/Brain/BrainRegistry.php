<?php

declare(strict_types=1);

namespace App\Brain;

use App\Repository\AddonRepository;
use App\Services\Session\SessionInterface;
use App\Services\Settings;
use App\Services\ThemeRegistry;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;

readonly class BrainRegistry
{
    public function __construct(
        private Settings $settings,
        private ContainerInterface $container,
        private ThemeRegistry $themeRegistry,
        private AddonRepository $addons,
    ) {
    }

    /** @return list<array{slug:string, type:string, name:string, description:string, avatar:string, theme:array}> */
    public function list(): array
    {
        $out = [];
        $rows = $this->addons->active('brain');
        $themes = $this->themeRegistry->resolveMany(array_map(
            static fn (array $row): mixed => $row['definition']['theme'] ?? BrainAvatar::THEME,
            $rows,
        ));
        foreach ($rows as $slug => $row) {
            $out[] = ['slug' => $slug] + $this->metadata($row['definition'], $themes[$slug]);
        }

        return $out;
    }

    public function has(string $slug): bool
    {
        return $this->instanceId($slug) !== null;
    }

    public function instanceId(string $slug): ?string
    {
        return $this->addons->active('brain')[$slug]['id'] ?? null;
    }

    public function get(
        string $slug,
        SessionInterface $session,
        ?string $threadId = null,
        ?string $instanceId = null,
    ): Agent|RagBrain {
        $definition = $this->resolve($slug, $instanceId);
        return match ($definition['type'] ?? 'agent') {
            'agent' => new YamlBrain($definition, $this->container, $session, $threadId),
            'rag' => new RagBrain($definition, $this->container, $session, $threadId),
            default => throw new InvalidArgumentException('Type inconnu pour cet assistant: ' . $slug),
        };
    }

    /** @return array{name:string, description:string, avatar:string, type:string, theme:array} */
    public function getMeta(string $slug, ?string $instanceId = null): array
    {
        $definition = $this->resolve($slug, $instanceId);
        return $this->metadata($definition, $this->themeRegistry->resolve($definition['theme'] ?? BrainAvatar::THEME));
    }

    /** @return array<string, mixed> */
    private function resolve(string $slug, ?string $instanceId): array
    {
        $row = $this->addons->active('brain')[$slug] ?? null;
        if ($row === null || ($instanceId !== null && $instanceId !== $row['id'])) {
            throw new InvalidArgumentException('Assistant inconnu: ' . $slug);
        }

        return $row['definition'];
    }

    private function metadata(array $definition, array $theme): array
    {
        $base = rtrim((string) $this->settings->get('base_url', ''), '/');
        $id = $definition['avatarId'] ?? '';
        return [
            'name' => $definition['name'],
            'description' => $definition['description'] ?? '',
            'avatar' => preg_match('~^https?://[^/]+~i', $base) && preg_match('/^[a-f0-9]{32}$/D', $id)
                ? $base . '/avatars/' . $id : '',
            'type' => $definition['type'] ?? 'agent',
            'theme' => $theme,
        ];
    }
}
