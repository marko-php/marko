<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgument;

use Marko\NonExistentPackage\Names;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class NotInstalledArgumentController
{
    #[Get('/maa/reports', name: Names::REPORTS)]
    public function reports(): Response
    {
        return new Response('ok');
    }
}
