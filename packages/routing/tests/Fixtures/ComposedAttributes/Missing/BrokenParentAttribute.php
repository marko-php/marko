<?php

declare(strict_types=1);

namespace Test\ComposedAttributesBroken;

use Attribute;
use Marko\NonExistentPackage\Attributes\MissingBase;

/**
 * Extends a class of a package that is not installed, so loading this class throws.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
readonly class BrokenParentAttribute extends MissingBase {}
