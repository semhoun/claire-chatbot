<?php

declare(strict_types=1);

use App\Middleware\AuthMiddleware;
use App\Middleware\BaseUrlMiddleware;
use App\Middleware\CorsMiddleware;
use App\Middleware\HttpSessionMiddleware;
use App\Middleware\PingMiddleware;
use App\Renderer\HtmlErrorRenderer;
use App\Renderer\JsonErrorRenderer;
use App\Services\Settings;
use RKA\Middleware\ProxyDetection;
use Slim\App;

return static function (App $app): void {
    $container = $app->getContainer();
    $settings = $container->get(Settings::class);

    // Must be first because called in reverse order, so Auth must be the last called
    $app->add(AuthMiddleware::class);
    // Auth inspects RouteContext; resolve routing inside the outer error handler.
    $app->addRoutingMiddleware();

    $app->add(HttpSessionMiddleware::class);
    $app->add(\Semhoun\SlimSession\Http\SessionMiddleware::class);
    $app->add(\App\Middleware\ResourceCapabilityMiddleware::class);
    $app->add(\App\Middleware\SessionFailureMiddleware::class);
    $app->add(BaseUrlMiddleware::class);
    $app->add(new ProxyDetection());
    $app->add(CorsMiddleware::class);
    // Answer before sessions and before CORS rewrites Cache-Control.
    $app->add(PingMiddleware::class);

    // Telegram webhook needs to bypass some middlewares if they are too restrictive (like OIDC)
    // But usually OIDC is only on specific routes or handled via session

    // Add error handling middleware.
    if ($settings->get('debug')) {
        $errorMiddleware = $app->addErrorMiddleware(true, true, true);
    } else {
        $errorMiddleware = $app->addErrorMiddleware(false, true, true);
    }

    $errorHandler = $errorMiddleware->getDefaultErrorHandler();
    $errorHandler->registerErrorRenderer('text/html', HtmlErrorRenderer::class);
    $errorHandler->registerErrorRenderer('application/json', JsonErrorRenderer::class);
    $errorHandler->setDefaultErrorRenderer('application/json', JsonErrorRenderer::class);
};
