<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgumentModules\InheritedParameterArgument;

use Marko\NonExistentPackage\Names;
use Marko\Routing\Attributes\FromQuery;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BaseController
{
    #[Get('/maa/collect/reports')]
    public function show(
        #[FromQuery(Names::REPORTS)] int $page = 1,
    ): Response {
        return new Response("page $page");
    }
}
