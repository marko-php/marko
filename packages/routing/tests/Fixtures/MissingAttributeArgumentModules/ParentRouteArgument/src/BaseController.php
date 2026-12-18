<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgumentModules\ParentRouteArgument;

use Marko\NonExistentPackage\Names;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BaseController
{
    #[Get('/maa/collect/index', name: Names::REPORTS)]
    public function index(): Response
    {
        return new Response('ok');
    }
}
