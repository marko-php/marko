<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgument;

use Marko\NonExistentPackage\Names;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Tagged(Names::TAG)]
class ParentClassAttributeController
{
    #[Get('/maa/parent-class')]
    public function index(): Response
    {
        return new Response('ok');
    }
}
