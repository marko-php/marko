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
#[Middleware(Names::TIMING)]
class ClassMiddlewareArgumentController
{
    #[Get('/maa/class-timing')]
    public function index(): Response
    {
        return new Response('ok');
    }
}
