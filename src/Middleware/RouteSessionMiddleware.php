<?php

declare(strict_types=1);

namespace App\Middleware;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Semhoun\SlimSession\Http\SessionMiddleware;
use Slim\MiddlewareDispatcher;
use Slim\Routing\RouteContext;

final readonly class RouteSessionMiddleware implements MiddlewareInterface
{
    public function __construct(private ContainerInterface $container)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (RouteContext::fromRequest($request)->getRoute()?->getName() === 'avatar.public') {
            return $handler->handle($request);
        }

        $sessions = new MiddlewareDispatcher($handler);
        $sessions->add($this->container->get(HttpSessionMiddleware::class));
        $sessions->add($this->container->get(SessionMiddleware::class));

        return $sessions->handle($request);
    }
}
