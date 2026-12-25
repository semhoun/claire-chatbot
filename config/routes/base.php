<?php

declare(strict_types=1);

use App\Controller\AvatarController;
use App\Controller\EmbedController;
use App\Controller\HomeController;
use App\Controller\ManifestController;
use Slim\App;

return static function (
    App $app,
): void {
    $app->get('/', [HomeController::class, 'index'])->setName('home');
    $app->get('/avatars/{id}', [AvatarController::class, 'published'])->setName('avatar.public');
    $app->get('/embed', [EmbedController::class, 'index'])->setName('embed');
    $app->get('/manifest.webmanifest', [ManifestController::class, 'index'])->setName('manifest');
};
