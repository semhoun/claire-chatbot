<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'avatar')]
class Avatar
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 32)]
    public readonly string $id;

    #[ORM\Column(type: 'string', length: 64, unique: true)]
    public readonly string $fingerprint;

    #[ORM\Column(type: 'string', length: 255)]
    public readonly string $name;

    #[ORM\Column(type: 'string', length: 32)]
    public readonly string $mime;

    #[ORM\Column(name: 'size_bytes', type: 'integer')]
    public readonly int $sizeBytes;

    #[ORM\Column(type: 'integer')]
    public readonly int $width;

    #[ORM\Column(type: 'integer')]
    public readonly int $height;
}
