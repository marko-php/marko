<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgument;

use Marko\NonExistentPackage\Names;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\RoutePrefix;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[RoutePrefix(Names::PREFIX)]
class ClassPrefixArgumentController
{
    #[Get('/maa/class-prefix')]
    public function index(): Response
    {
        return new Response('ok');
    }
}
