<?php

declare(strict_types=1);

namespace Test\InheritRouteMiddleware;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\InheritRoute;
use Marko\Routing\Attributes\WithoutMiddleware;
use Marko\Routing\Http\Response;
use Test\StatelessModule\FirstGlobalMiddleware;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Preference(replaces: ParentTwo::class)]
#[WithoutMiddleware(FirstGlobalMiddleware::class)]
class ChildTwo extends ParentTwo
{
    #[InheritRoute]
    public function edit(): Response
    {
        return new Response('ok');
    }
}
