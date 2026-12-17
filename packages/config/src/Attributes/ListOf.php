<?php

declare(strict_types=1);

namespace Marko\Config\Attributes;

use Attribute;

/**
 * Names the entry type of an array parameter: 'string', 'int', 'float', 'bool' or a backed enum class.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
readonly class ListOf
{
    public function __construct(
        public string $type,
    ) {}
}
