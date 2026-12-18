<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgumentModules\MisspelledOnlyRoute;

use Marko\Routing\Attributes\Gett;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class ReportsController
{
    #[Gett('/maa/collect/misspelled')]
    public function reports(): Response
    {
        return new Response('ok');
    }
}
