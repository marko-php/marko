<?php

declare(strict_types=1);

namespace Test\InheritRouteMiddleware;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class ParentTwo
{
    #[Get('/ir/two/index')]
    public function index(): Response
    {
        return new Response('ok');
    }

    #[Get('/ir/two/edit')]
    public function edit(): Response
    {
        return new Response('ok');
    }
}
