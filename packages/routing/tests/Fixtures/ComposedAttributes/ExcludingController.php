<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[WithoutAudit]
class ExcludingController
{
    #[Get('/ca/excluding/both')]
    #[WithoutGuard]
    public function both(): Response
    {
        return new Response('ok');
    }

    #[Get('/ca/excluding/class-only')]
    public function classOnly(): Response
    {
        return new Response('ok');
    }
}
