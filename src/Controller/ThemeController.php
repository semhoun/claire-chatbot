<?php

declare(strict_types=1);

namespace App\Controller;

use JsonException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Repository\ThemeRepository;
use App\Services\ThemeValidator;

final readonly class ThemeController
{
    use AdminResponse;

    public function __construct(private ThemeRepository $themes, private ThemeValidator $validator)
    {
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->json($response, ['themes' => $this->themes->catalog()]);
    }

    public function create(Request $request, Response $response): Response
    {
        $data = $this->input($request);
        $slug = $data['slug'] ?? null;
        $errors = $this->errors($data);
        if (! is_string($slug) || ! preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $slug)) {
            $errors['slug'] = 'Commencez par une lettre, puis utilisez a-z, 0-9 ou - (64 caractères maximum).';
        }
        if ($errors !== []) {
            return $this->invalid($response, $errors);
        }

        try {
            $row = $this->themes->create($slug, $data['active'], $data['definition']);
        } catch (UniqueConstraintViolationException) {
            return $this->invalid($response, ['slug' => 'Ce slug existe déjà.'], 409);
        }

        return $this->json($response, $row, 201);
    }

    public function change(Request $request, Response $response, array $args): Response
    {
        $data = $this->input($request);
        $row = $this->themes->byId($args['id']);
        if ($row === null || ($data['version'] ?? null) !== $row['version']) {
            return $this->json($response, ['message' => ThemeRepository::CONFLICT], 409);
        }
        foreach (['id', 'slug'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== $row[$key]) {
                return $this->invalid($response, [$key => 'Ce champ est immuable.']);
            }
        }
        if ($request->getMethod() === 'DELETE') {
            if (($data['confirm'] ?? null) !== $row['slug']) {
                return $this->invalid($response, ['confirm' => 'Saisissez le slug exact.']);
            }
            $conflict = $this->themes->change($row['id'], $row['version'], false, null);
        } else {
            $errors = $this->errors($data);
            if ($errors !== []) {
                return $this->invalid($response, $errors);
            }
            $conflict = $this->themes->change($row['id'], $row['version'], $data['active'], $data['definition']);
        }

        return $conflict === null
            ? $response->withHeader('Cache-Control', 'no-store')->withStatus(204)
            : $this->json($response, $conflict, 409);
    }

    private function input(Request $request): array
    {
        // Slim's associative parser loses the distinction between {} and [].
        try {
            $body = json_decode((string) $request->getBody(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }
        $data = (array) $body;
        if (is_object($body->definition ?? null)) {
            $data['definition'] = (array) $body->definition;
            foreach (['tokens', 'variants'] as $section) {
                $value = $data['definition'][$section] ?? null;
                $data['definition'][$section] = is_object($value) ? (array) $value : null;
            }
        } else {
            $data['definition'] = null;
        }

        return $data;
    }

    private function errors(array $data): array
    {
        $errors = is_array($data['definition'] ?? null)
            ? $this->validator->errors($data['definition'])
            : ['definition' => 'Définition requise.'];
        if (! is_bool($data['active'] ?? null)) {
            $errors['active'] = 'État booléen requis.';
        }

        return $errors;
    }
}
