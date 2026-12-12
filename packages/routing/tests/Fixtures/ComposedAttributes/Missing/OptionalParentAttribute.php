<?php

declare(strict_types=1);

namespace Test\ComposedAttributesOptional;

use Attribute;
use Marko\NonExistentPackage\Attributes\MissingBase;

/**
 * Extends a class of a Marko package that is not installed, so loading this class throws.
 */
#[Attribute(Attribute::TARGET_METHOD)]
readonly class OptionalParentAttribute extends MissingBase {}
