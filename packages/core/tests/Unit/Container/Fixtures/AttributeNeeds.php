<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Container\Fixtures;

use Attribute;
use Marko\Core\Container\BuildsInstanceInterface;
use Marko\Core\Container\ContainerInterface;

#[Attribute(Attribute::TARGET_CLASS)]
readonly class AttributeNeeds implements BuildsInstanceInterface
{
    /**
     * @param class-string $needed
     */
    public function __construct(
        private string $needed,
    ) {}

    public function build(
        string $class,
        ContainerInterface $container,
    ): object {
        $container->get($this->needed);

        return new $class();
    }
}
