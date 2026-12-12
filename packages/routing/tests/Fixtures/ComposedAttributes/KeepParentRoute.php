<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Attribute;
use Marko\Routing\Attributes\InheritRoute;

#[Attribute(Attribute::TARGET_METHOD)]
class KeepParentRoute extends InheritRoute {}
