<?php

declare(strict_types=1);

namespace Test\ComposedAttributesUninstalled;

use Marko\NonExistentPackage\Attributes\SomeAttribute;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[SomeAttribute('test')]
class UninstalledMarkoAttributeController
{
    #[Get('/ca/uninstalled/index')]
    public function index(): Response
    {
        return new Response('ok');
    }
}
