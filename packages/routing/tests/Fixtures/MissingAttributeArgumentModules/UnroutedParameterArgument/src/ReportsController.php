<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgumentModules\UnroutedParameterArgument;

use Marko\NonExistentPackage\Names;
use Marko\Routing\Attributes\FromQuery;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class ReportsController
{
    #[Get('/maa/collect/reports')]
    public function reports(): Response
    {
        return new Response('ok');
    }

    public function helper(
        #[FromQuery(Names::REPORTS)] int $page = 1,
    ): Response {
        return new Response("page $page");
    }
}
