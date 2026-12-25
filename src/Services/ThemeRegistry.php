<?php

declare(strict_types=1);

namespace App\Services;

use Psr\Log\LoggerInterface;
use App\Brain\BrainAvatar;
use App\Repository\ThemeRepository;

final readonly class ThemeRegistry
{
    public function __construct(
        private ThemeRepository $themes,
        private ThemeValidator $validator,
        private LoggerInterface $logger,
    ) {
    }

    /** @return array{preset:string, tokens:array<string, string>, variants:array<string, string>} */
    public function resolve(mixed $theme): array
    {
        return $this->resolveMany([$theme])[0];
    }

    /** One consistent snapshot per bootstrap, never retained across worker requests. */
    public function resolveMany(array $references): array
    {
        $catalog = $this->catalog();
        return array_map(function (mixed $reference) use ($catalog): array {
            $slug = $reference ?? BrainAvatar::THEME;
            if (! is_string($slug) || ! isset($catalog[$slug])) {
                $this->logger->warning('Thème absent ou inactif', ['slug' => is_string($slug) ? $slug : null]);
                $slug = BrainAvatar::THEME;
            }
            return ['preset' => $slug] + ($catalog[$slug] ?? ['tokens' => [], 'variants' => []]);
        }, $references);
    }

    /** @return list<string> */
    public function presets(): array
    {
        return array_keys($this->catalog());
    }

    public function accepts(mixed $theme): bool
    {
        return is_string($theme) && isset($this->catalog()[$theme]);
    }

    private function catalog(): array
    {
        $catalog = $this->themes->active();
        foreach ($catalog as $slug => $definition) {
            if (! is_string($slug) || ! preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $slug)
                || ! is_array($definition) || $this->validator->errors($definition) !== []) {
                $this->logger->warning('Thème invalide ignoré', ['slug' => $slug]);
                unset($catalog[$slug]);
            }
        }
        return $catalog;
    }
}
