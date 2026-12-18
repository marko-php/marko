<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgument;

use Attribute;

/**
 * An attribute the router does not read.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
readonly class Tagged
{
    public function __construct(
        public string $label,
    ) {}
}
