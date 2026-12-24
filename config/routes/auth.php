<?php

declare(strict_types=1);

use App\Controller\AuthController;
use Slim\App;
use Slim\Interfaces\RouteCollectorProxyInterface as Group;

return static function (App $app): void {
    // SSO-only: no local login form route
    $app->post('/logout', [AuthController::class, 'logout'])->setName('logout');

    // OpenID Connect (SSO)
    $app->group('/auth', static function (Group $group): void {
        $group->post('/remember', [AuthController::class, 'remember'])->setName('auth.remember');
        $group->post('/admin-check', [AuthController::class, 'adminCheck'])->setName('auth.admin_check');
        $group->get('/status', [AuthController::class, 'status'])
            ->setName('auth.status');
        $group->post('/refresh', [AuthController::class, 'refresh'])
            ->setName('auth.refresh');
        $group->post('/resource-token', [AuthController::class, 'resourceToken'])
            ->setName('auth.resource_token');
        $group->get('/sso', [AuthController::class, 'ssoRedirect'])->setName('auth.sso');
        $group->get('/callback', [AuthController::class, 'ssoCallback'])->setName('auth.callback');
        $group->post('/embed/exchange', [AuthController::class, 'embedExchange'])
            ->setName('auth.embed.exchange');
    });
};
