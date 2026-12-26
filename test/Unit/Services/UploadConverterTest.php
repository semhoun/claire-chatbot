<?php

declare(strict_types=1);

namespace App\Test\Unit\Services;

use App\Services\Settings;
use App\Services\UploadConverter;
use Mpdf\Mpdf;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Process\ExecutableFinder;

final class UploadConverterTest extends TestCase
{
    private InMemoryExporter $exporter;
    private ExportingReader $reader;
    private ScopeInterface $scope;

    protected function setUp(): void
    {
        $this->exporter = new InMemoryExporter();
        $this->reader = new ExportingReader($this->exporter);
        $provider = MeterProvider::builder()->addReader($this->reader)->build();
        $this->scope = Configurator::create()->withMeterProvider($provider)->activate();
    }

    protected function tearDown(): void
    {
        $this->scope->detach();
        $this->reader->shutdown();
    }

    private function assertOcrMetrics(?string $error = null): void
    {
        $this->reader->collect();
        $metrics = $this->exporter->collect();
        self::assertCount(3, $metrics);
        $attributes = $error === null
            ? ['claire.ocr.outcome' => 'success']
            : ['claire.ocr.outcome' => 'error', 'error.type' => $error];
        $points = [];
        foreach ($metrics as $metric) {
            self::assertSame('claire.ocr', $metric->instrumentationScope->getName());
            self::assertCount(1, $metric->data->dataPoints);
            $point = $metric->data->dataPoints[0];
            self::assertSame($attributes, $point->attributes->toArray());
            $points[$metric->name] = $point;
        }
        self::assertSame(1, $points['claire.ocr.requests']->value);
        self::assertSame(2, $points['claire.ocr.pages']->value);
        self::assertSame(1, $points['claire.ocr.request.duration']->count);
        self::assertGreaterThan(0, $points['claire.ocr.request.duration']->sum);
    }

    private function pdf(): string
    {
        $finder = new ExecutableFinder();
        if ($finder->find('pdfinfo') === null || $finder->find('pdftotext') === null) {
            self::markTestSkipped('Requires poppler-utils');
        }
        $pdf = new Mpdf(['tempDir' => sys_get_temp_dir() . '/claire-ocr-tests']);
        $pdf->WriteHTML('First page<pagebreak />Second page');

        return $pdf->OutputBinaryData();
    }

    /** @param array<string, mixed> $options */
    private function converter(MockHttpClient $client, array $options = []): UploadConverter
    {
        $settings = new Settings(['ocr' => $options + [
            'enabled' => true,
            'baseUri' => 'https://ocr.example/v1/',
            'key' => 'test-key',
            'model' => 'custom-model',
            'timeout' => 17,
            'maxPages' => 2,
            'maxSizeMb' => 1,
        ]]);

        return new UploadConverter($settings, $client);
    }

    public function testLocalExtractionNeverContactsMistral(): void
    {
        $client = new MockHttpClient();
        $converter = $this->converter($client, ['enabled' => false]);
        $text = $converter->convert('application/pdf', $this->pdf());
        self::assertStringContainsString('First page', $text);
        self::assertStringContainsString('Second page', $text);
        self::assertSame(0, $client->getRequestsCount());
        $this->reader->collect();
        self::assertSame([], $this->exporter->collect());
    }

    public function testConfiguredRequestAndMarkdownInPageOrder(): void
    {
        $pdf = $this->pdf();
        $response = new MockResponse('{"pages":[{"index":0,"markdown":"# A"},{"index":1,"markdown":"B"}]}');
        $client = new MockHttpClient($response);
        $text = $this->converter($client)->convert('application/pdf', $pdf);
        self::assertSame("# A\n\nB", $text);
        $this->assertOcrMetrics();
        self::assertSame('POST', $response->getRequestMethod());
        self::assertSame('https://ocr.example/v1/ocr', $response->getRequestUrl());
        $options = $response->getRequestOptions();
        self::assertContains('Authorization: Bearer test-key', $options['headers']);
        self::assertSame(0, $options['max_redirects']);
        self::assertEquals(17, $options['max_duration']);
        $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('custom-model', $body['model']);
        self::assertSame('data:application/pdf;base64,' . base64_encode($pdf), $body['document']['document_url']);
    }

    public function testPageLimitBeforeBilling(): void
    {
        $client = new MockHttpClient();
        $this->expectException(\LengthException::class);
        try {
            $this->converter($client, ['maxPages' => 1])->convert('application/pdf', $this->pdf());
        } finally {
            self::assertSame(0, $client->getRequestsCount());
            $this->reader->collect();
            self::assertSame([], $this->exporter->collect());
        }
    }

    public function testInvalidInputAndNonPdfDoNotLeaveServer(): void
    {
        $client = new MockHttpClient();
        $converter = $this->converter($client);
        self::assertSame('abc', $converter->convert('text/plain', 'abc'));
        $this->expectException(\UnexpectedValueException::class);
        $converter->convert('application/pdf', 'not a pdf');
    }

    public function testDoesNotIndexPartialResponses(): void
    {
        $client = new MockHttpClient(new MockResponse('{"pages":[{"index":0,"markdown":"partial"}]}'));
        $this->expectExceptionMessage('Incomplete Mistral OCR response');
        try {
            $this->converter($client)->convert('application/pdf', $this->pdf());
        } finally {
            $this->assertOcrMetrics('invalid_response');
        }
    }

    public function testBlankMarkdownIsNotCountedAsSuccess(): void
    {
        $response = new MockResponse('{"pages":[{"index":0,"markdown":" "},{"index":1,"markdown":""}]}');
        $this->expectExceptionMessage('No readable PDF text');
        try {
            $this->converter(new MockHttpClient($response))->convert('application/pdf', $this->pdf());
        } finally {
            $this->assertOcrMetrics('empty_text');
        }
    }

    public function testProviderFailureDoesNotRetryOrReturnLocalText(): void
    {
        $pdf = $this->pdf();
        $client = new MockHttpClient(new MockResponse('private data', ['http_code' => 429]));
        $this->expectExceptionMessage('Mistral OCR request failed');
        try {
            $this->converter($client)->convert('application/pdf', $pdf);
        } finally {
            self::assertSame(1, $client->getRequestsCount());
            $this->assertOcrMetrics('request_failed');
        }
    }

    public function testBrokenTelemetryPreservesResultAndError(): void
    {
        $pdf = $this->pdf();
        $client = new MockHttpClient([
            new MockResponse('{"pages":[{"index":0,"markdown":"A"},{"index":1,"markdown":"B"}]}'),
            new MockResponse('private data', ['http_code' => 500]),
        ]);
        $provider = $this->createMock(MeterProviderInterface::class);
        $provider->expects(self::exactly(2))->method('getMeter')->willThrowException(new \RuntimeException());
        $scope = Configurator::create()->withMeterProvider($provider)->activate();
        try {
            $converter = $this->converter($client);
            self::assertSame("A\n\nB", $converter->convert('application/pdf', $pdf));
            $this->expectExceptionMessage('Mistral OCR request failed');
            $converter->convert('application/pdf', $pdf);
        } finally {
            $scope->detach();
        }
    }

    public function testSizeLimitBeforeParsing(): void
    {
        $this->expectException(\LengthException::class);
        $this->converter(new MockHttpClient())->convert('application/pdf', str_repeat('x', 1048577));
    }

    public function testMissingKeyRefusesConversion(): void
    {
        $pdf = $this->pdf();
        $this->expectExceptionMessage('Invalid Mistral OCR configuration');
        $this->converter(new MockHttpClient(), ['key' => ''])->convert('application/pdf', $pdf);
    }
}
