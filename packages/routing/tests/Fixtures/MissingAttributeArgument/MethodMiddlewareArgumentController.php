<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgument;

use Marko\NonExistentPackage\Names;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class MethodMiddlewareArgumentController
{
    #[Get('/maa/timing')]
    #[Middleware(Names::TIMING)]
    public function timing(): Response
    {
        return new Response('ok');
    }
}
