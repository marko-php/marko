<?php

declare(strict_types=1);

namespace Marko\Core\Container;

use Closure;
use Psr\Container\ContainerInterface as PsrContainerInterface;
use SensitiveParameter;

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
     * Invoke a callable. A parameter named in $arguments gets that value as it is; the others are resolved from the container.
     *
     * @param array<string, mixed> $arguments Values keyed by parameter name
     */
    public function call(
        Closure $callable,
        #[SensitiveParameter] array $arguments = [],
    ): mixed;

    /**
     * Instances already resolved, keyed by binding identifier. Never
     * forces instantiation — returns only what has already been built.
     * Pass an interface to return only instances implementing it.
     *
     * @return array<string, object>
     */
    public function resolvedInstances(?string $interface = null): array;
}
