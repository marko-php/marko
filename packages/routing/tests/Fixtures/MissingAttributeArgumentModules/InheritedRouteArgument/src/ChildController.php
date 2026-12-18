<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgumentModules\InheritedRouteArgument;

use Marko\Core\Attributes\Preference;
use Marko\NonExistentPackage\Names;
use Marko\Routing\Attributes\InheritRoute;
use Marko\Routing\Http\Response;
use Test\MissingAttributeArgument\Tagged;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Preference(replaces: BaseController::class)]
class ChildController extends BaseController
{
    #[InheritRoute]
    #[Tagged(Names::TAG)]
    public function index(): Response
    {
        return new Response('ok');
    }
}
