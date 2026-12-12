<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Attribute;
use Marko\Routing\Attributes\DisableRoute;

#[Attribute(Attribute::TARGET_METHOD)]
readonly class Hidden extends DisableRoute {}
