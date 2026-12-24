<?php

declare(strict_types=1);

namespace App\Controller;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Repository\AddonRepository;
use App\Services\AddonValidator;
use App\Services\Settings;
use App\Services\ThemeRegistry;

final readonly class AddonController
{
    private const string CONFLICT = 'Cet addon a changé ou a été supprimé. Rechargez la liste.';

    public function __construct(
        private AddonRepository $addons,
        private AddonValidator $validator,
        private Settings $settings,
        private ThemeRegistry $themes,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->json($response, [
            'addons' => $this->addons->catalog(),
            'themes' => $this->themes->presets(),
        ]);
    }

    public function create(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        $family = $data['family'] ?? null;
        $slug = $data['slug'] ?? null;
        if (! in_array($family, ['brain', 'workflow'], true)) {
            return $this->invalid($response, ['family' => 'Famille inconnue.']);
        }

        $errors = $this->errors($family, $data);
        if (! is_string($slug) || ! preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $slug)) {
            $errors['slug'] = 'Commencez par une lettre, puis utilisez a-z, 0-9, - ou _ (64 caractères maximum).';
        } elseif ($family === 'brain' && $slug === 'reset') {
            return $this->invalid($response, ['slug' => 'Slug réservé.'], 409);
        }
        if ($errors !== []) {
            return $this->invalid($response, $errors);
        }

        try {
            if ($family === 'brain') {
                $data['definition'] += ['type' => 'agent'];
            }
            $row = $this->addons->create($family, $slug, $data['active'], $data['definition']);
        } catch (UniqueConstraintViolationException) {
            return $this->invalid($response, ['slug' => 'Ce slug existe déjà dans cette famille.'], 409);
        }

        return $this->json($response, $row, 201);
    }

    public function change(Request $request, Response $response, array $args): Response
    {
        $data = (array) $request->getParsedBody();
        $id = $args['id'];
        $row = $this->addons->byId($id);
        if ($row === null || ($data['version'] ?? null) !== $row['version']) {
            return $this->json($response, ['message' => self::CONFLICT], 409);
        }
        foreach (['id', 'family', 'slug'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== $row[$key]) {
                return $this->invalid($response, [$key => 'Ce champ est immuable.']);
            }
        }
        if ($request->getMethod() === 'DELETE') {
            return $this->delete($response, $row, $data['confirm'] ?? null);
        }

        $errors = $this->errors($row['family'], $data);
        if ($errors !== []) {
            return $this->invalid($response, $errors);
        }
        if ($row['family'] === 'brain') {
            $data['definition'] += ['type' => $row['definition']['type']];
        }
        if (! $this->addons->revise($id, $row['version'], $data['active'], $data['definition'])) {
            return $this->json($response, ['message' => self::CONFLICT], 409);
        }

        return $response->withStatus(204);
    }

    private function delete(Response $response, array $row, mixed $confirm): Response
    {
        if ($confirm !== $row['slug']) {
            return $this->invalid($response, ['confirm' => 'Saisissez le slug exact.']);
        }

        $defaults = $row['family'] === 'brain'
            ? ['session.defaultParams.brain_avatar']
            : ['session.defaultParams.comfyui_workflow', 'tools.comfyui.default_workflow'];
        foreach ($defaults as $key) {
            if (trim((string) $this->settings->get($key)) === $confirm) {
                return $this->json($response, ['message' => "Valeur par défaut : $key."], 409);
            }
        }
        $reason = $this->addons->removeUnused($row['id'], $row['version']);
        if ($reason !== null) {
            return $this->json($response, ['message' => "Suppression impossible : $reason."], 409);
        }

        return $response->withStatus(204);
    }

    private function errors(string $family, array $data): array
    {
        $errors = is_array($data['definition'] ?? null)
            ? $this->validator->errors($family, $data['definition'])
            : ['definition' => 'Définition requise.'];
        if (! is_bool($data['active'] ?? null)) {
            $errors['active'] = 'État booléen requis.';
        }

        return $errors;
    }

    private function invalid(Response $response, array $errors, int $status = 422): Response
    {
        return $this->json($response, ['message' => reset($errors), 'errors' => $errors], $status);
    }

    private function json(Response $response, array $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR));
        return $response->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store')->withStatus($status);
    }
}
