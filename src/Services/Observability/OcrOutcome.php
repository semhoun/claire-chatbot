<?php

declare(strict_types=1);

namespace App\Services\Observability;

use OpenTelemetry\API\Globals;
use Throwable;

enum OcrOutcome: string
{
    case Success = 'success';
    case RequestFailed = 'request_failed';
    case InvalidResponse = 'invalid_response';
    case EmptyText = 'empty_text';

    public function record(int $pages, float $seconds): void
    {
        $attributes = $this === self::Success
            ? ['claire.ocr.outcome' => 'success']
            : ['claire.ocr.outcome' => 'error', 'error.type' => $this->value];

        try {
            $meter = Globals::meterProvider()->getMeter('claire.ocr');
            $meter->createCounter('claire.ocr.requests', '{request}')->add(1, $attributes);
            $meter->createHistogram('claire.ocr.request.duration', 's')->record($seconds, $attributes);
            $meter->createCounter('claire.ocr.pages', '{page}')->add($pages, $attributes);
        } catch (Throwable) {
            // Telemetry must not replace the conversion result or its exception.
        }
    }
}
