<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AddonRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: AddonRepository::class)]
#[ORM\Table(name: 'addon')]
#[ORM\UniqueConstraint(name: 'uniq_addon_family_slug', columns: ['family', 'slug'])]
class Addon
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 32)]
    public readonly string $id;

    #[ORM\Version]
    #[ORM\Column(type: 'integer')]
    public private(set) int $version = 1;

    public function __construct(
        #[ORM\Column(type: 'string', length: 8)]
        public readonly string $family,
        #[ORM\Column(type: 'string', length: 64)]
        public readonly string $slug,
        #[ORM\Column(type: 'json')]
        public array $definition,
        #[ORM\Column(type: 'boolean')]
        public bool $active = true,
    ) {
        $this->id = bin2hex(random_bytes(16));
    }
}
