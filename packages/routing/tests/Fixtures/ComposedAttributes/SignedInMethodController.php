<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class SignedInMethodController
{
    #[Get('/ca/method/private')]
    #[SignedIn]
    public function private(): Response
    {
        return new Response('ok');
    }

    #[Get('/ca/method/public')]
    public function public(): Response
    {
        return new Response('ok');
    }
}
