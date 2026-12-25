<?php

declare(strict_types=1);

namespace App\Test\Support;

use Psr\Log\NullLogger;
use App\Repository\ThemeRepository;
use App\Services\ThemeRegistry;
use App\Services\ThemeValidator;

final class FixtureThemes extends ThemeRepository
{
    public function __construct(private array $catalog)
    {
    }

    #[\Override]
    public function active(): array
    {
        return $this->catalog;
    }

    public static function registry(array $catalog = []): ThemeRegistry
    {
        return new ThemeRegistry(new self($catalog), new ThemeValidator(), new NullLogger());
    }
}
