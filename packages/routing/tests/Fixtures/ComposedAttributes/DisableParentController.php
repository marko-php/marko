<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class DisableParentController
{
    #[Get('/ca/disable/edit')]
    public function edit(): Response
    {
        return new Response('parent');
    }

    #[Get('/ca/disable/keep')]
    public function keep(): Response
    {
        return new Response('parent');
    }
}
