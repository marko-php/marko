<?php

declare(strict_types=1);

namespace Test\InheritRouteMiddleware;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\InheritRoute;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;
use Test\StatelessModule\RouteOnlyMiddleware;
use Test\StatelessModule\SecondGlobalMiddleware;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Preference(replaces: ParentFive::class)]
#[Middleware(RouteOnlyMiddleware::class)]
class ChildFive extends ParentFive
{
    #[InheritRoute]
    #[Middleware(SecondGlobalMiddleware::class)]
    public function edit(): Response
    {
        return new Response('ok');
    }
}
