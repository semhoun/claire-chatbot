<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

use App\Services\Settings;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class OcrSettingsTest extends TestCase
{
    public function testEnabledOcrLoadsUnderItsOwnKey(): void
    {
        putenv('SESSION_JWT_SECRET=' . bin2hex(random_bytes(32)));
        putenv('MISTRAL_OCR_ENABLED=true');
        putenv('MISTRAL_OCR_API_URL=https://ocr.example/v1/');
        putenv('MISTRAL_OCR_API_KEY=test-key');
        putenv('MISTRAL_OCR_MODEL=ocr-test');
        putenv('MISTRAL_OCR_TIMEOUT=invalid');
        $settings = Settings::load();
        self::assertSame('test-key', $settings->get('ocr.key'));
        self::assertSame('https://ocr.example/v1', $settings->get('ocr.baseUri'));
        self::assertSame(120, $settings->get('ocr.timeout'));
    }

    public function testLocalModeStillChecksPageLimit(): void
    {
        putenv('MISTRAL_OCR_ENABLED=false');
        putenv('MISTRAL_OCR_API_KEY');
        putenv('PDF_MAX_PAGES=0');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('PDF_MAX_PAGES');
        require Settings::getAppRoot() . '/config/settings/ocr.php';
    }
}
