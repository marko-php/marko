<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[ApiPrefix]
class ApiPrefixedController
{
    #[Get('/things', name: 'things')]
    public function index(): Response
    {
        return new Response('ok');
    }
}
