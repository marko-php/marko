<?php

declare(strict_types=1);

namespace Marko\Routing\Controller;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * A controller of an installed Marko package that uses #[RoutePrefix] without importing it.
 *
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[RoutePrefix('/x')]
class MissingUseMarkoController
{
    #[Get('/ca/missing-marko/index')]
    public function index(): Response
    {
        return new Response('ok');
    }
}
