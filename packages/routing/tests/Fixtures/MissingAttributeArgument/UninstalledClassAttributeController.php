<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgument;

use Marko\NonExistentPackage\Attributes\SomeAttribute;
use Marko\NonExistentPackage\Names;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[SomeAttribute(Names::TIMING)]
class UninstalledClassAttributeController
{
    #[Get('/maa/uninstalled-class')]
    public function index(): Response
    {
        return new Response('ok');
    }
}
