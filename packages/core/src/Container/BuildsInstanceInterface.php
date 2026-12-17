<?php

declare(strict_types=1);

namespace Marko\Core\Container;

/**
 * A class attribute that builds the class it is on, in place of constructor autowiring.
 *
 * The container shares what it returns, as it does for a singleton.
 */
interface BuildsInstanceInterface
{
    /**
     * @template T of object
     * @param class-string<T> $class The class to build: after Preferences, so maybe not the one that was asked for
     * @return T
     */
    public function build(
        string $class,
        ContainerInterface $container,
    ): object;
}
