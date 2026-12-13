<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class HiddenRouteController
{
    #[Get('/ca/hidden/shown')]
    public function shown(): Response
    {
        return new Response('ok');
    }

    #[Get('/ca/hidden/hidden')]
    #[Hidden]
    public function hidden(): Response
    {
        return new Response('ok');
    }
}
