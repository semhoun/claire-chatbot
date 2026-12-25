<?php

declare(strict_types=1);

use App\Controller\AddonController;
use App\Controller\ThemeController;
use App\Middleware\AdminMiddleware;
use Slim\App;
use Slim\Interfaces\RouteCollectorProxyInterface as Group;

return static function (App $app): void {
    $app->group('/admin/addons', static function (Group $group): void {
        $group->get('', [AddonController::class, 'index'])->setName('admin.addons');
        $group->post('', [AddonController::class, 'create'])->setName('admin.addons.create');
        $group->map(['PUT', 'DELETE'], '/{id}', [AddonController::class, 'change'])->setName('admin.addons.change');
    })->add(AdminMiddleware::class);
    $app->group('/admin/themes', static function (Group $group): void {
        $group->get('', [ThemeController::class, 'index'])->setName('admin.themes');
        $group->post('', [ThemeController::class, 'create'])->setName('admin.themes.create');
        $group->map(['PUT', 'DELETE'], '/{id}', [ThemeController::class, 'change'])->setName('admin.themes.change');
    })->add(AdminMiddleware::class);
};
