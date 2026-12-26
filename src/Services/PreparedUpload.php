<?php

declare(strict_types=1);

namespace App\Services;

final readonly class PreparedUpload
{
    public function __construct(
        public ?string $filename,
        public string $mimeType,
        public string $content,
        public string $processed,
    ) {
    }
}
