<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'avatar_import_pending')]
class AvatarImportPending
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: Addon::class)]
    #[ORM\JoinColumn(name: 'addon_id', nullable: false, onDelete: 'CASCADE')]
    public readonly Addon $addon;

    #[ORM\Column(type: 'text')]
    public readonly string $source;
}
