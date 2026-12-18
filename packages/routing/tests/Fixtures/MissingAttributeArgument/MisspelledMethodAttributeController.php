<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgument;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Gett;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class MisspelledMethodAttributeController
{
    #[Get('/maa/spelling')]
    #[Gett('/maa/spelling-again')]
    public function spelling(): Response
    {
        return new Response('ok');
    }
}
