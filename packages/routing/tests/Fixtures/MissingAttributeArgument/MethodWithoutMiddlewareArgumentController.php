<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgument;

use Marko\NonExistentPackage\Names;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\WithoutMiddleware;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class MethodWithoutMiddlewareArgumentController
{
    #[Get('/maa/logging')]
    #[WithoutMiddleware(Names::LOGGING)]
    public function logging(): Response
    {
        return new Response('ok');
    }
}
