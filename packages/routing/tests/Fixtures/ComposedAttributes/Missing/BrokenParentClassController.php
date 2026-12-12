<?php

declare(strict_types=1);

namespace Test\ComposedAttributesBroken;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[BrokenParentAttribute]
class BrokenParentClassController
{
    #[Get('/ca/broken/class')]
    public function index(): Response
    {
        return new Response('ok');
    }
}
