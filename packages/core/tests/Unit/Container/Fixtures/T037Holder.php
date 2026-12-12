<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Container\Fixtures;

readonly class T037Holder
{
    public function __construct(
        public ?T037Value $value = null,
        public int $count = 5,
    ) {}
}
