<?php

declare(strict_types=1);

namespace Test\InheritedMethodMiddlewareExcluded;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\WithoutMiddleware;
use Marko\Routing\Http\Response;
use Test\InheritedMethodMiddleware\GuardMiddleware;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Preference(replaces: ParentFour::class)]
class ChildFour extends ParentFour
{
    #[Get('/inherit/w')]
    #[WithoutMiddleware(GuardMiddleware::class)]
    public function action(): Response
    {
        return new Response('ok');
    }
}
