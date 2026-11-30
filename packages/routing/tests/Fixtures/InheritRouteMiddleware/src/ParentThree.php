<?php

declare(strict_types=1);

namespace Test\InheritRouteMiddleware;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;
use Test\InheritedMethodMiddleware\GuardMiddleware;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class ParentThree
{
    #[Get('/ir/three/edit')]
    #[Middleware(GuardMiddleware::class)]
    public function edit(): Response
    {
        return new Response('ok');
    }
}
