<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

/**
 * One public or protected constant, or one enum case. The value is not recorded.
 */
readonly class ConstantSurface
{
    public function __construct(
        public string $name,
        public Visibility $visibility,
        public ?string $type,
        public bool $final,
        public bool $enumCase,
        public bool $internal,
    ) {}
}
