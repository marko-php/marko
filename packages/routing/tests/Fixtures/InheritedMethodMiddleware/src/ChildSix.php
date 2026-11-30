<?php

declare(strict_types=1);

namespace Test\InheritedMethodMiddleware;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;
use Test\StatelessModule\RouteOnlyMiddleware;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Preference(replaces: Middle::class)]
class ChildSix extends Middle
{
    #[Get('/inherit/tiers')]
    #[Middleware(RouteOnlyMiddleware::class)]
    public function action(): Response
    {
        return new Response('ok');
    }
}
