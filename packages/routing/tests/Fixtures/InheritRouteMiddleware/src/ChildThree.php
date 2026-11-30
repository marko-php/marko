<?php

declare(strict_types=1);

namespace Test\InheritRouteMiddleware;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\InheritRoute;
use Marko\Routing\Attributes\WithoutMiddleware;
use Marko\Routing\Http\Response;
use Test\InheritedMethodMiddleware\GuardMiddleware;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Preference(replaces: ParentThree::class)]
class ChildThree extends ParentThree
{
    #[InheritRoute]
    #[WithoutMiddleware(GuardMiddleware::class)]
    public function edit(): Response
    {
        return new Response('ok');
    }
}
