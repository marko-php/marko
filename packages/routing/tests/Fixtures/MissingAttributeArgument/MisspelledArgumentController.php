<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgument;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Marko\Routing\Misspelled\Names;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class MisspelledArgumentController
{
    #[Get('/maa/reports', name: Names::REPORTS)]
    public function reports(): Response
    {
        return new Response('ok');
    }
}
