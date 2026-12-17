<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Container\Fixtures;

readonly class AttributeBuiltWide
{
    public function __construct(
        public string $label = 'wide',
        public int $extra = 0,
    ) {}
}
