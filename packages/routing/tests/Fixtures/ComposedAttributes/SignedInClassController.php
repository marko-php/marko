<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[SignedIn]
class SignedInClassController
{
    #[Get('/ca/class/index')]
    public function index(): Response
    {
        return new Response('ok');
    }

    #[Get('/ca/class/show')]
    public function show(): Response
    {
        return new Response('ok');
    }
}
