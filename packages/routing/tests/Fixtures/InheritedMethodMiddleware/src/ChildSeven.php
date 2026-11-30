<?php

declare(strict_types=1);

namespace Test\InheritedMethodMiddleware;

use Marko\Core\Attributes\Preference;

#[Preference(replaces: MiddleSeven::class)]
class ChildSeven extends MiddleSeven {}
