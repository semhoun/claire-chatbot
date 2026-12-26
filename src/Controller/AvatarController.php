<?php

declare(strict_types=1);

namespace App\Controller;

use App\Services\AvatarLibrary;
use InvalidArgumentException;
use JsonException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

final readonly class AvatarController
{
    use AdminResponse;

    public function __construct(private AvatarLibrary $avatars)
    {
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->json($response, ['avatars' => $this->avatars->catalog()]);
    }

    public function create(Request $request, Response $response): Response
    {
        $file = $request->getUploadedFiles()['file'] ?? null;
        if (! $file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK
            || $file->getSize() > AvatarLibrary::MAX_BYTES) {
            return $this->invalid($response, ['file' => 'Sélectionnez une image de 1 Mio maximum.']);
        }
        try {
            $stream = $file->getStream();
            $bytes = '';
            while (! $stream->eof() && strlen($bytes) <= AvatarLibrary::MAX_BYTES) {
                $chunk = $stream->read(8192);
                if ($chunk === '') {
                    break;
                }
                $bytes .= $chunk;
            }
            $avatar = $this->avatars->import($bytes, $file->getClientFilename() ?? 'Avatar');
        } catch (InvalidArgumentException $e) {
            return $this->invalid($response, ['file' => $e->getMessage()]);
        }
        return $this->json($response, ['avatar' => $avatar], 201);
    }

    public function delete(Request $request, Response $response, string $id): Response
    {
        try {
            $data = json_decode((string) $request->getBody(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }
        if (($data->confirm ?? null) !== $id) {
            return $this->invalid($response, ['confirm' => 'Confirmez la suppression de cet avatar.']);
        }
        if (! $this->avatars->delete($id)) {
            return $this->json($response, ['message' => 'Avatar utilisé ou déjà supprimé.'], 409);
        }
        return $response->withStatus(204);
    }

    public function preview(Request $request, Response $response, string $id): Response
    {
        return $this->image($response, $this->avatars->read($id, true));
    }

    public function published(Request $request, Response $response, string $id): Response
    {
        return $this->image($response, $this->avatars->read($id));
    }

    private function image(Response $response, ?array $image): Response
    {
        $response = $response->withHeader('Cache-Control', 'no-store')->withHeader('X-Content-Type-Options', 'nosniff');
        if ($image === null) {
            return $response->withStatus(404);
        }
        $response->getBody()->write($image['bytes']);
        return $response->withHeader('Content-Type', $image['mime']);
    }
}
