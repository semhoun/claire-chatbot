<?php

declare(strict_types=1);

namespace App\Services;

final class AddonUnavailable extends \RuntimeException
{
    public const string MESSAGE = 'Agent ou workflow indisponible. Veuillez modifier votre sélection.';

    public const array ERROR = ['error' => 'addon_unavailable', 'message' => self::MESSAGE];
}
