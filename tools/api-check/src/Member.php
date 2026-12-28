<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

/**
 * A member as a class-like has it, with the class-like that declares it.
 */
readonly class Member
{
    public function __construct(
        public string $declaredBy,
        public MethodSurface|PropertySurface|ConstantSurface $surface,
    ) {}
}
