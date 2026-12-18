<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgumentModules\ParentRouteArgument;

use Marko\Core\Attributes\Preference;

#[Preference(replaces: BaseController::class)]
class ChildController extends BaseController {}
