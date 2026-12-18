<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgument;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Test\MissingAttributeArgument\Absent\Names;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class AppClassArgumentController
{
    #[Get('/maa/reports', name: Names::REPORTS)]
    public function reports(): Response
    {
        return new Response('ok');
    }
}
