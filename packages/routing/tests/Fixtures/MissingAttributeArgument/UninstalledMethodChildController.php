<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgument;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class UninstalledMethodChildController extends UninstalledMethodAttributeController
{
    #[Get('/maa/uninstalled-method-child')]
    public function index(): Response
    {
        return new Response('child');
    }
}
