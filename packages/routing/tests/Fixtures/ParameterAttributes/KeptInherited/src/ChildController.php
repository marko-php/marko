<?php

declare(strict_types=1);

namespace Test\ParameterAttributes\KeptInherited;

use Marko\Core\Attributes\Preference;

#[Preference(replaces: BaseController::class)]
class ChildController extends BaseController {}
