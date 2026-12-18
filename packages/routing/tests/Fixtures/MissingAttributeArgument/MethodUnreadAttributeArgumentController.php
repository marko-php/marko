<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgument;

use Marko\NonExistentPackage\Names;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class MethodUnreadAttributeArgumentController
{
    #[Get('/maa/tagged')]
    #[Tagged(Names::TAG)]
    public function tagged(): Response
    {
        return new Response('ok');
    }
}
