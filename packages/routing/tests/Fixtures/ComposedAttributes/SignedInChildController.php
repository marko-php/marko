<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Marko\Core\Attributes\Preference;

#[Preference(replaces: SignedInParentController::class)]
class SignedInChildController extends SignedInParentController {}
