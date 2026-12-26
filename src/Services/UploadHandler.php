<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Session\HttpSession;
use App\Services\Session\SessionInterface;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

final readonly class UploadHandler
{
    public function __construct(private Settings $settings, private UploadConverter $converter)
    {
    }

    /** @return PreparedUpload|int Prepared upload or HTTP error status. */
    public function prepare(ServerRequestInterface $request, SessionInterface $session, bool $forRag): PreparedUpload|int
    {
        $file = $request->getUploadedFiles()['file'] ?? null;
        if (! $file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            return 400;
        }
        if ($session instanceof HttpSession) {
            $session->saveAndClose();
        }

        $filename = $file->getClientFilename();
        $extension = strtolower(pathinfo($filename ?? '', PATHINFO_EXTENSION));
        $declared = strtolower($file->getClientMediaType() ?? '');
        if (in_array($extension, ['svg', 'svgz'], true) || str_contains($declared, 'svg')
            || in_array($extension, $this->settings->get('files.upload.forbidden_extensions'), true)) {
            return 400;
        }

        $size = $file->getSize();
        if ($forRag && ($extension === 'pdf' || $declared === 'application/pdf')
            && $size > $this->converter->maxPdfBytes()) {
            return 413;
        }

        $stream = $file->getStream();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        // Bound disguised PDFs and streams with missing or inaccurate size metadata too.
        $content = $forRag ? Utils::copyToString($stream, 5) : '';
        if ($content === '%PDF-') {
            $limit = $this->converter->maxPdfBytes();
            if ($size > $limit) {
                return 413;
            }
            $content .= Utils::copyToString($stream, $limit + 1 - strlen($content));
            if (strlen($content) > $limit) {
                return 413;
            }
        } else {
            $content .= $stream->getContents();
        }

        $mime = new \finfo(FILEINFO_MIME_TYPE)->buffer($content);
        if ($mime === false || ! in_array($mime, $this->settings->get('files.upload.allowed_mime_types'), true)
            || str_contains($mime, 'svg')
            || preg_match('/<\s*(?:[a-z0-9_-]+:)?svg\b/i', str_replace("\0", '', $content))) {
            return 400;
        }

        try {
            $processed = $forRag ? $this->converter->convert($mime, $content) : $content;
        } catch (\LengthException) {
            return 413;
        } catch (\UnexpectedValueException) {
            return 422;
        } catch (\RuntimeException) {
            return 502;
        }

        return new PreparedUpload($filename, $mime, $content, $processed);
    }
}
