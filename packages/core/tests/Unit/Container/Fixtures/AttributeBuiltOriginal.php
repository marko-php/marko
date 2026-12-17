<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Container\Fixtures;

readonly class AttributeBuiltOriginal
{
    public function __construct(
        public string $label = 'original',
    ) {}
}
