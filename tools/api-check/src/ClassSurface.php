<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

/**
 * The public and protected API of one class-like.
 */
readonly class ClassSurface
{
    /**
     * @param ?string $backingType of a backed enum
     * @param list<string> $interfaces the ones a class or enum implements, or an interface extends
     * @param list<string> $traits
     * @param array<string, MethodSurface> $methods by name
     * @param array<string, PropertySurface> $properties by name
     * @param array<string, ConstantSurface> $constants constants and enum cases, by name
     */
    public function __construct(
        public string $name,
        public Kind $kind,
        public ?string $backingType,
        public bool $final,
        public bool $abstract,
        public bool $readonly,
        public ?string $parent,
        public array $interfaces,
        public array $traits,
        public array $methods,
        public array $properties,
        public array $constants,
        public bool $internal,
    ) {}
}
