<?php

declare(strict_types=1);

namespace Test\InheritedMethodMiddleware;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Preference(replaces: ParentOne::class)]
class ChildOne extends ParentOne
{
    #[Get('/inherit/x')]
    public function action(): Response
    {
        return new Response('ok');
    }
}
