<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

/**
 * One public or protected property, declared or promoted from a constructor parameter. Hooks are not recorded.
 */
readonly class PropertySurface
{
    public function __construct(
        public string $name,
        public Visibility $visibility,
        public Visibility $setVisibility,
        public ?string $type,
        public bool $static,
        public bool $final,
        public bool $abstract,
        public bool $readonly,
        public bool $internal,
    ) {}
}
