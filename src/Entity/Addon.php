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
        #[ORM\Column(type: 'boolean')]
        public bool $active = true,
        #[ORM\Column(name: 'brain_type', type: 'string', length: 8, nullable: true)]
        public ?string $brainType = null,
        #[ORM\Column(type: 'string', length: 120, nullable: true)]
        public ?string $name = null,
        #[ORM\Column(type: 'text', nullable: true)]
        public ?string $description = null,
        #[ORM\ManyToOne(targetEntity: Avatar::class)]
        #[ORM\JoinColumn(name: 'avatar_id', onDelete: 'RESTRICT')]
        public ?Avatar $portrait = null,
        #[ORM\Column(type: 'text', nullable: true)]
        public ?string $instruction = null,
        #[ORM\ManyToOne(targetEntity: Theme::class)]
        #[ORM\JoinColumn(name: 'theme_id', referencedColumnName: 'id')]
        public ?Theme $theme = null,
        #[ORM\Column(type: 'string', length: 120, nullable: true)]
        public ?string $label = null,
        #[ORM\Column(type: 'text', nullable: true)]
        public ?string $workflow = null,
    ) {
        $this->id = bin2hex(random_bytes(16));
    }
}
