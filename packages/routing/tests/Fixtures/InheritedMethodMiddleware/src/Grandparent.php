<?php

declare(strict_types=1);

namespace Test\InheritedMethodMiddleware;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class Grandparent
{
    #[Get('/inherit/tiers')]
    #[Middleware(GuardMiddleware::class)]
    public function action(): Response
    {
        return new Response('ok');
    }
}
