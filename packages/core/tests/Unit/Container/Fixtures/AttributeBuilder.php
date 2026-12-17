<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Container\Fixtures;

use Attribute;
use Marko\Core\Container\BuildsInstanceInterface;
use Marko\Core\Container\ContainerInterface;

#[Attribute(Attribute::TARGET_CLASS)]
readonly class AttributeBuilder implements BuildsInstanceInterface
{
    public function __construct(
        private string $label,
    ) {}

    public function build(
        string $class,
        ContainerInterface $container,
    ): object {
        return new $class($this->label);
    }
}
