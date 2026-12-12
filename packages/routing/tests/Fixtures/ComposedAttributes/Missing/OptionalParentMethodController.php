<?php

declare(strict_types=1);

namespace Test\ComposedAttributesOptional;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class OptionalParentMethodController
{
    #[Get('/ca/optional/index')]
    #[OptionalParentAttribute]
    public function index(): Response
    {
        return new Response('ok');
    }
}
