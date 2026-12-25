<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'addon_welcome')]
class AddonWelcome
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: Addon::class)]
        #[ORM\JoinColumn(name: 'addon_id', nullable: false, onDelete: 'CASCADE')]
        public readonly Addon $addon,
        #[ORM\Id]
        #[ORM\Column(type: 'integer')]
        public readonly int $ordinal,
        #[ORM\Column(type: 'text')]
        public string $message,
    ) {
    }
}
