<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

/**
 * One parameter of a method. The value of a default is not recorded.
 */
readonly class ParameterSurface
{
    public function __construct(
        public string $name,
        public ?string $type,
        public bool $hasDefault,
        public bool $variadic,
        public bool $byReference,
    ) {}
}
