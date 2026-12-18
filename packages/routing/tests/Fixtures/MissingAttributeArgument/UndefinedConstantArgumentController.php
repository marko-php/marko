<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgument;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class UndefinedConstantArgumentController
{
    #[Get('/maa/constant', name: Tagged::NO_SUCH_CONSTANT)]
    public function index(): Response
    {
        return new Response('ok');
    }
}
