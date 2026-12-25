<?php

declare(strict_types=1);

namespace App\Controller;

use Psr\Http\Message\ResponseInterface as Response;

trait AdminResponse
{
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
