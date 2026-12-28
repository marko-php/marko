<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

/**
 * One public or protected method.
 */
readonly class MethodSurface
{
    /**
     * @param list<ParameterSurface> $parameters in order
     */
    public function __construct(
        public string $name,
        public Visibility $visibility,
        public bool $static,
        public bool $final,
        public bool $abstract,
        public ?string $returnType,
        public array $parameters,
        public bool $internal,
    ) {}
}
