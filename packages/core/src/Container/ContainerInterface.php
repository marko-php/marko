<?php

declare(strict_types=1);

namespace Marko\Core\Container;

use Closure;
use Psr\Container\ContainerInterface as PsrContainerInterface;

interface ContainerInterface extends PsrContainerInterface
{
    /**
     * Bind an interface or class to an implementation class or factory closure.
     */
    public function bind(
        string $interface,
        string|Closure $implementation,
    ): void;

    /**
     * Register a class as a singleton (shared instance).
     */
    public function singleton(string $id): void;

    /**
     * Register a pre-built instance for an interface or class.
     */
    public function instance(
        string $id,
        object $instance,
    ): void;

    /**
     * Invoke a callable with auto-resolved dependencies.
     */
    public function call(Closure $callable): mixed;

    /**
     * Instances already resolved, keyed by binding identifier. Never
     * forces instantiation — returns only what has already been built.
     * Pass an interface to return only instances implementing it.
     *
     * @return array<string, object>
     */
    public function resolvedInstances(?string $interface = null): array;
}
