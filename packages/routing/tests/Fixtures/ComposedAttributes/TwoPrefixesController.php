<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\RoutePrefix;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[ApiPrefix]
#[RoutePrefix('/x')]
class TwoPrefixesController
{
    #[Get('/things')]
    public function index(): Response
    {
        return new Response('ok');
    }
}
