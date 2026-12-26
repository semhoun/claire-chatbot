<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\File;
use App\Entity\User;
use App\Services\Auth;
use App\Services\PreparedUpload;
use App\Services\RagServiceInterface;
use App\Services\Session\HttpSession;
use App\Services\Session\Trait\SessionFromRequest;
use App\Services\Settings;
use App\Services\UploadHandler;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Ramsey\Uuid\Uuid;

final readonly class FileController
{
    use SessionFromRequest;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private Filesystem $filesystem,
        private Settings $settings,
        private RagServiceInterface $ragService,
        private UploadHandler $uploads,
    ) {
    }

    public function list(Request $request, Response $response): Response
    {
        $session = $this->getSession($request);

        $userId = (string) $session->get(Auth::USERID);
        if ($userId === '') {
            return $response->withStatus(403);
        }

        $files = $this->entityManager->getRepository(File::class)->listByUser($userId);
        $response->getBody()->write(json_encode([
            'files' => array_values(array_map(static fn (File $file): array => [
                'fileId' => $file->getFileId(),
                'filename' => $file->getFilename(),
                'mimeType' => $file->getMimeType(),
                'sizeBytes' => $file->getSizeBytes(),
                'createdAt' => $file->getCreatedAt()->format(DATE_ATOM),
            ], $files)),
            'acceptedExt' => $this->settings->get('files.upload.acceptedExt'),
        ], JSON_THROW_ON_ERROR));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Retourne le nombre de fichiers pour l'utilisateur courant.
     */
    public function count(Request $request, Response $response): Response
    {
        $session = $this->getSession($request);

        $userId = (string) $session->get(Auth::USERID);
        if ($userId === '') {
            return $response->withStatus(403);
        }

        $count = $this->entityManager->getRepository(File::class)->countByUserId($userId);
        $response->getBody()->write((string) $count);
        return $response;
    }

    public function upload(Request $request, Response $response): Response
    {
        return $this->storeUpload($request, $response, forRag: false);
    }

    public function uploadRag(Request $request, Response $response): Response
    {
        return $this->storeUpload($request, $response, forRag: true);
    }

    public function delete(Request $request, Response $response): Response
    {
        $session = $this->getSession($request);

        $userId = (string) $session->get(Auth::USERID);
        if ($userId === '') {
            return $response->withStatus(403);
        }

        $user = $this->entityManager->getRepository(User::class)->find($userId);
        if ($user === null) {
            return $response->withStatus(403);
        }

        $id = (string) $request->getAttribute('id');

        $file = $this->entityManager->getRepository(File::class)->findOneBy(['fileId' => $id, 'user' => $user]);
        if ($file === null) {
            return $response->withStatus(404);
        }

        $path = $file->getFilePath() ?? $file->getFileId();
        if ($this->filesystem->fileExists($path)) {
            $this->filesystem->delete($path);
        }

        $this->entityManager->remove($file);
        $this->entityManager->flush();

        // Return the updated JSON list.
        return $this->list($request, $response);
    }

    /**
     * Serve a generated file from the filesystem.
     */
    public function serve(Request $request, Response $response): Response
    {
        $response = $response->withHeader('Cache-Control', 'private, no-store');
        $session = $this->getSession($request);

        $userId = (string) $session->get(Auth::USERID);
        if ($userId === '') {
            return $response->withStatus(403);
        }

        $user = $this->entityManager->getRepository(User::class)->find($userId);
        if ($user === null) {
            return $response->withStatus(403);
        }

        $id = (string) $request->getAttribute('id');

        /** @var File|null $file */
        $file = $this->entityManager->getRepository(File::class)->findOneBy(['fileId' => $id, 'user' => $user]);

        if ($file === null) {
            return $response->withStatus(404);
        }

        if ($session instanceof HttpSession) {
            $session->saveAndClose();
        }

        $path = $file->getFilePath();

        if ($path === null || ! $this->filesystem->fileExists($path)) {
            return $response->withStatus(404);
        }

        $mimeType = $this->filesystem->mimeType($path);
        if ($request->getMethod() === 'HEAD') {
            $contentLength = $this->filesystem->fileSize($path);
        } else {
            $content = $this->filesystem->read($path);
            $contentLength = strlen($content);
            $response->getBody()->write($content);
        }

        $response = $response
            ->withHeader('Content-Type', $mimeType)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Length', (string) $contentLength);

        // Only passive formats may be displayed under the application origin.
        $extension = strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION));
        if (! in_array(strtolower($mimeType), [
            'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'text/plain', 'audio/mpeg',
        ], true)
            || in_array($extension, ['svg', 'svgz', 'html', 'htm', 'xhtml', 'xml', 'js'], true)) {
            $filename = preg_replace('/[\x00-\x1f\x7f]/', '', $file->getFilename());
            return $response->withHeader('Content-Type', 'application/octet-stream')
                ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
                ->withHeader('Content-Disposition', 'attachment; filename="' . addcslashes($filename, '"\\') . '"');
        }

        if ($file->fileType() !== File::FILE_TYPE_IMAGE) {
            return $response->withHeader('Content-Disposition', 'inline; filename="' . addcslashes($file->getFilename(), '"\\') . '"');
        }

        return $response;
    }

    private function storeUpload(Request $request, Response $response, bool $forRag): Response
    {
        $session = $this->getSession($request);

        $userId = (string) $session->get(Auth::USERID);
        if ($userId === '') {
            return $response->withStatus(403);
        }

        $user = $this->entityManager->getReference(User::class, $userId);
        if ($user === null) {
            return $response->withStatus(403);
        }

        $file = $this->uploads->prepare($request, $session, $forRag);
        if (is_int($file)) {
            return $response->withStatus($file);
        }

        $entity = $this->createFileEntity($file, $user);
        $path = $entity->getFilePath() ?? $entity->getFileId();
        $this->filesystem->write($path, $file->content);
        $stored = false;
        try {
            $this->entityManager->persist($entity);
            $this->entityManager->flush();
            $stored = true;
            if ($forRag) {
                $this->ragService->createFromFile($entity, $user, $file->processed);
            }
        } catch (\Throwable $failure) {
            try {
                if ($stored) {
                    $this->entityManager->remove($entity);
                    $this->entityManager->flush();
                }
            } finally {
                $this->filesystem->delete($path);
            }
            throw $failure;
        }

        return $forRag ? $response->withStatus(201) : $this->list($request, $response);
    }

    private function createFileEntity(PreparedUpload $uploadedFile, User $user): File
    {
        $fileId = Uuid::uuid4()->toString();
        $extension = pathinfo($uploadedFile->filename ?? '', PATHINFO_EXTENSION);
        $diskFilename = $fileId . ($extension !== '' ? '.' . $extension : '');
        $localPath = $this->settings->get('files.upload.path') . '/' . $user->getId() . '/' . $diskFilename;

        $file = new File();
        $file->setUser($user);
        $file->setFilename($uploadedFile->filename ?? 'fichier');
        $file->setMimeType($uploadedFile->mimeType);
        $file->setFileId($fileId);
        $file->setFilePath($localPath);
        $file->setSizeBytes(strlen($uploadedFile->content));

        return $file;
    }
}
