<?php

declare(strict_types=1);

namespace Test\InheritedMethodMiddlewareExcluded;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;
use Test\InheritedMethodMiddleware\GuardMiddleware;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class ParentFour
{
    #[Get('/inherit/w')]
    #[Middleware(GuardMiddleware::class)]
    public function action(): Response
    {
        return new Response('ok');
    }
}
