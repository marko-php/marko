<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgumentModules\AppClassOnlyRoute;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Test\MissingAttributeArgumentModules\Absent\Names;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class ReportsController
{
    #[Get('/maa/collect/reports', name: Names::REPORTS)]
    public function reports(): Response
    {
        return new Response('ok');
    }
}
