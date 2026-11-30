<?php

declare(strict_types=1);

namespace Test\InheritRouteMiddleware;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class ParentFour
{
    #[Get('/ir/four/edit')]
    public function edit(): Response
    {
        return new Response('ok');
    }
}
