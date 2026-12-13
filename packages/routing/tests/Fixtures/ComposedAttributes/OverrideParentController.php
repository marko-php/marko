<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class OverrideParentController
{
    #[Get('/ca/override/edit')]
    #[SignedIn]
    #[WithoutAudit]
    public function edit(): Response
    {
        return new Response('parent');
    }
}
