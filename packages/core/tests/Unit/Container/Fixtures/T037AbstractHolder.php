<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Container\Fixtures;

readonly class T037AbstractHolder
{
    public function __construct(
        public ?T037AbstractValue $value = null,
    ) {}
}
