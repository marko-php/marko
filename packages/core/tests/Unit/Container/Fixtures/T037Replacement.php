<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Container\Fixtures;

class T037Replacement extends T037Value
{
    /** @noinspection PhpMissingParentConstructorInspection - Public constructor replaces the private one */
    public function __construct() {}
}
