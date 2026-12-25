<?php

declare(strict_types=1);

namespace App\Test\Unit;

use Closure;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use DI\Bridge\Slim\Bridge;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use App\Services\Settings;

final class RouteSignatureTest extends TestCase
{
    public function testRequiredValueParametersMatchRoutePlaceholders(): void
    {
        $app = Bridge::create();
        (require Settings::getAppRoot() . '/config/routes.php')($app);
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            $handler = $route->getCallable();
            $signature = match (true) {
                $handler instanceof Closure => new ReflectionFunction($handler),
                is_array($handler) => new ReflectionMethod(...$handler),
                default => new ReflectionMethod($handler, '__invoke'),
            };
            preg_match_all('/\{(\w+)[:}]/', $route->getPattern(), $matches);
            foreach ($signature->getParameters() as $parameter) {
                $type = $parameter->getType();
                if ($parameter->isOptional() || ($type instanceof ReflectionNamedType && !$type->isBuiltin())) {
                    continue;
                }
                self::assertContains($parameter->getName(), $matches[1], $route->getPattern());
            }
        }
    }

    public function testOptionsReturnsNoContent(): void
    {
        $app = Bridge::create();
        (require Settings::getAppRoot() . '/config/routes.php')($app);
        $request = (new ServerRequestFactory())->createServerRequest('OPTIONS', '/admin/themes/123');
        self::assertSame(204, $app->handle($request)->getStatusCode());
    }
}
