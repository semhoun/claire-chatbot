<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Observability\OcrOutcome;
use LengthException;
use RuntimeException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use UnexpectedValueException;

final readonly class UploadConverter
{
    public function __construct(
        private Settings $settings,
        private ?HttpClientInterface $client = null,
    ) {
    }

    public function convert(?string $mimeType, string $data): string
    {
        return match ($mimeType) {
            'application/xhtml+xml', 'text/html' => Markdown::fromHtml($data),
            'application/pdf' => $this->pdf($data),
            default => $data,
        };
    }

    public function maxPdfBytes(): int
    {
        return $this->settings->get('ocr.maxSizeMb') * 1024 * 1024;
    }

    private function pdf(string $data): string
    {
        if (strlen($data) > $this->maxPdfBytes()) {
            throw new LengthException('PDF exceeds size limit');
        }
        if (! str_starts_with($data, '%PDF-')) {
            throw new UnexpectedValueException('Invalid PDF header');
        }

        // Check the actual page count locally before any billable request.
        $info = $this->poppler(['pdfinfo', '-'], $data);
        if (! preg_match('/^Pages:\h+(\d+)\h*$/m', $info, $matches) || (int) $matches[1] < 1) {
            throw new UnexpectedValueException('Invalid PDF page count');
        }
        $count = (int) $matches[1];
        if ($count > $this->settings->get('ocr.maxPages')) {
            throw new LengthException('PDF exceeds page limit');
        }

        return $this->settings->get('ocr.enabled') === true
            ? $this->mistral($data, $count)
            : $this->readableText($this->poppler(['pdftotext', '-enc', 'UTF-8', '-nopgbrk', '-', '-'], $data));
    }

    private function readableText(string $text): string
    {
        if (trim($text) === '') {
            throw new UnexpectedValueException('No readable PDF text');
        }

        return $text;
    }

    /** @param list<string> $command */
    private function poppler(array $command, string $pdf): string
    {
        $process = new Process($command, env: ['LC_ALL' => 'C'], input: $pdf, timeout: 30);
        if ($process->run() !== 0) {
            if ($process->getExitCode() === 127) {
                throw new RuntimeException('Poppler is not installed');
            }
            throw new UnexpectedValueException('Unreadable PDF');
        }

        return $process->getOutput();
    }

    private function mistral(string $pdf, int $count): string
    {
        $baseUri = rtrim((string) $this->settings->get('ocr.baseUri'), '/');
        $key = trim((string) $this->settings->get('ocr.key'));
        $model = trim((string) $this->settings->get('ocr.model'));
        $timeout = $this->settings->get('ocr.timeout');
        if ($key === '' || $model === '' || $timeout < 1 || ! str_starts_with($baseUri, 'https://')) {
            throw new RuntimeException('Invalid Mistral OCR configuration');
        }

        $client = $this->client ?? HttpClient::create();
        $outcome = OcrOutcome::RequestFailed;
        $started = hrtime(true);
        try {
            $response = $client->request('POST', $baseUri . '/ocr', [
                'auth_bearer' => $key,
                'max_redirects' => 0,
                'max_duration' => $timeout,
                'timeout' => $timeout,
                'json' => [
                    'model' => $model,
                    'document' => [
                        'type' => 'document_url',
                        'document_url' => 'data:application/pdf;base64,' . base64_encode($pdf),
                    ],
                    'include_image_base64' => false,
                ],
            ]);
            $pages = $response->toArray()['pages'] ?? null;
            $outcome = OcrOutcome::InvalidResponse;
            $text = $this->markdown($pages, $count);
            $outcome = OcrOutcome::EmptyText;
            $this->readableText($text);
            $outcome = OcrOutcome::Success;

            return $text;
        } catch (ExceptionInterface|\InvalidArgumentException) {
            throw new RuntimeException('Mistral OCR request failed');
        } finally {
            $outcome->record($count, (hrtime(true) - $started) / 1e9);
        }
    }

    private function markdown(mixed $pages, int $count): string
    {
        if (! is_array($pages) || ! array_is_list($pages) || count($pages) !== $count) {
            throw new RuntimeException('Incomplete Mistral OCR response');
        }
        foreach ($pages as $index => $page) {
            if (($page['index'] ?? null) !== $index || ! is_string($page['markdown'] ?? null)) {
                throw new RuntimeException('Invalid Mistral OCR page');
            }
        }

        return implode("\n\n", array_column($pages, 'markdown'));
    }
}
