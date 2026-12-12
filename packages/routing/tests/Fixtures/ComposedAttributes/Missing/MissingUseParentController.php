<?php

declare(strict_types=1);

namespace Test\ComposedAttributesMissing;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * Uses #[SignedIn] without importing it, so the attribute class does not exist.
 *
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[SignedIn]
class MissingUseParentController
{
    #[Get('/ca/missing-parent/index')]
    public function index(): Response
    {
        return new Response('ok');
    }
}
