<?php

declare(strict_types=1);

namespace App\Test\Unit\Controller;

use App\Controller\FileController;
use App\Controller\RagController;
use App\Entity\File;
use App\Entity\RagDocument;
use App\Entity\User;
use App\Services\Auth;
use App\Services\RagServiceInterface;
use App\Services\Session\InMemorySession;
use App\Services\Settings;
use App\Services\UploadConverter;
use DI\Container;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Psr7\Utils;
use League\Flysystem\Filesystem;
use Mpdf\Mpdf;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Psr7\UploadedFile;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Process\ExecutableFinder;

final class RagUploadTest extends TestCase
{
    private Container $container;
    private MockHttpClient $client;

    protected function setUp(): void
    {
        $settings = new Settings([
            'files' => ['upload' => [
                'path' => 'uploads', 'acceptedExt' => '.txt,.pdf',
                'allowed_mime_types' => ['text/plain', 'application/pdf'], 'forbidden_extensions' => ['php'],
            ]],
            'ocr' => [
                'enabled' => true, 'baseUri' => 'https://ocr.invalid', 'key' => 'test', 'model' => 'test',
                'timeout' => 5, 'maxSizeMb' => 1, 'maxPages' => 1,
            ],
        ]);
        $user = new User();
        $user->setId('user');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getReference')->willReturn($user);
        $this->client = new MockHttpClient();
        $this->container = new Container();
        $this->container->set(Settings::class, $settings);
        $this->container->set(EntityManagerInterface::class, $em);
        $this->container->set(Filesystem::class, $this->createMock(Filesystem::class));
        $this->container->set(RagServiceInterface::class, $this->createMock(RagServiceInterface::class));
        $this->container->set(UploadConverter::class, new UploadConverter($settings, $this->client));
    }

    private function upload(UploadedFileInterface $file, bool $store): int
    {
        $request = new ServerRequestFactory()->createServerRequest('POST', '/')
            ->withAttribute('session', new InMemorySession([Auth::USERID => 'user']))
            ->withUploadedFiles(['file' => $file]);
        $response = $store
            ? $this->container->get(FileController::class)->uploadRag($request, new Response())
            : $this->container->get(RagController::class)->upload($request, new Response());

        return $response->getStatusCode();
    }

    private function pdf(): string
    {
        if (new ExecutableFinder()->find('pdfinfo') === null) {
            self::markTestSkipped('Requires poppler-utils');
        }
        $pdf = new Mpdf(['tempDir' => sys_get_temp_dir() . '/claire-ocr-tests']);
        $pdf->WriteHTML('Source');
        return $pdf->OutputBinaryData();
    }

    public function testBothRoutesConvertDisguisedPdfAndOnlyFileRouteStoresOriginal(): void
    {
        $pdf = $this->pdf();
        $this->client->setResponseFactory(static fn () => new MockResponse(
            '{"pages":[{"index":0,"markdown":"Extracted"}]}'
        ));
        $this->container->get(Filesystem::class)->expects(self::once())->method('write')->with(self::anything(), $pdf);
        $this->container->get(EntityManagerInterface::class)->expects(self::once())->method('persist')
            ->with(self::callback(static fn (File $file): bool => $file->getMimeType() === 'application/pdf'));
        $rag = $this->container->get(RagServiceInterface::class);
        $rag->expects(self::once())->method('createFromFile')->with(self::anything(), self::anything(), 'Extracted')
            ->willReturn(new RagDocument());
        $rag->expects(self::once())->method('createFromText')->with(self::anything(), 'note.txt', 'Extracted')
            ->willReturn(new RagDocument());
        foreach ([true, false] as $store) {
            $upload = new UploadedFile(Utils::streamFor($pdf), 'note.txt', 'text/plain', strlen($pdf));
            self::assertSame($store ? 201 : 200, $this->upload($upload, $store));
        }
        self::assertSame(2, $this->client->getRequestsCount());
    }

    public static function failures(): iterable
    {
        yield 'forbidden extension' => ['script.PHP', 'content', 400];
        yield 'disallowed MIME' => ['note.txt', '<html><body>content</body></html>', 400];
        yield 'embedded SVG' => ['note.txt', 'content <svg/>', 400];
        yield 'known oversized PDF' => ['large.pdf', '', 413];
        yield 'unknown size' => ['large.txt', '%PDF-', 413];
        yield 'invalid PDF' => ['note.txt', '%PDF-1.4 invalid', 422];
        yield 'OCR outage' => ['note.txt', null, 502];
    }

    #[DataProvider('failures')]
    public function testBothRoutesFailBeforeStorage(string $name, ?string $data, int $status): void
    {
        $this->container->get(Filesystem::class)->expects(self::never())->method('write');
        $this->container->get(EntityManagerInterface::class)->expects(self::never())->method('persist');
        $rag = $this->container->get(RagServiceInterface::class);
        $rag->expects(self::never())->method('createFromFile');
        $rag->expects(self::never())->method('createFromText');
        $this->client->setResponseFactory(static fn () => new MockResponse('', ['http_code' => 503]));
        $data ??= $this->pdf();
        foreach ([true, false] as $store) {
            if ($name === 'large.pdf') {
                $upload = $this->createMock(UploadedFileInterface::class);
                $upload->method('getClientFilename')->willReturn($name);
                $upload->method('getSize')->willReturn(1048577);
                $upload->expects(self::never())->method('getStream');
            } else {
                $stream = Utils::streamFor($data === '%PDF-' ? $data . str_repeat('x', 2000000) : $data);
                $upload = new UploadedFile($stream, $name, 'text/plain');
            }
            self::assertSame($status, $this->upload($upload, $store));
            if ($data === '%PDF-') {
                self::assertSame(1048577, $stream->tell());
            }
        }
        self::assertSame($status === 502 ? 2 : 0, $this->client->getRequestsCount());
    }
}
