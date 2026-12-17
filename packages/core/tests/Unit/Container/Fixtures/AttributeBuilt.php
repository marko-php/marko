<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Container\Fixtures;

#[AttributeBuilder('built')]
readonly class AttributeBuilt implements AttributeBuiltContract
{
    public function __construct(
        public string $label,
    ) {}

    public function getLabel(): string
    {
        return $this->label;
    }
}
