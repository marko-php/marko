<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Container\Fixtures;

class T037Value
{
    private function __construct() {}

    public static function make(): self
    {
        return new self();
    }
}
