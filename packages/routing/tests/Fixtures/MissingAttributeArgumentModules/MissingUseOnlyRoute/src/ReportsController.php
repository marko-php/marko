<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgumentModules\MissingUseOnlyRoute;

use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class ReportsController
{
    #[Get('/maa/collect/missing-use')]
    public function reports(): Response
    {
        return new Response('ok');
    }
}
