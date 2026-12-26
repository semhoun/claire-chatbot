<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ThemeRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ThemeRepository::class)]
#[ORM\Table(name: 'theme')]
#[ORM\UniqueConstraint(name: 'uniq_theme_slug', columns: ['slug'])]
class Theme
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 32)]
    public readonly string $id;

    #[ORM\Version]
    #[ORM\Column(type: 'integer')]
    public private(set) int $version = 1;

    /** @var array<string, array<string, string>> */
    #[ORM\Column(type: 'json')]
    public array $definition;

    public function __construct(
        #[ORM\Column(type: 'string', length: 64)]
        public readonly string $slug,
        array $definition,
        #[ORM\Column(type: 'boolean')]
        public bool $active = true,
    ) {
        $this->id = bin2hex(random_bytes(16));
        $this->definition = self::sections($definition);
    }

    /** Keep empty sections as JSON objects on both storage and HTTP boundaries. */
    public static function sections(array $definition): array
    {
        return ['tokens' => (object) $definition['tokens'], 'variants' => (object) $definition['variants']];
    }
}
