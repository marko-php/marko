<?php

declare(strict_types=1);

namespace Marko\Core\Container;

use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use ReflectionException;
use SensitiveParameter;

interface ObjectFactoryInterface
{
    /**
     * Build a new instance of a class, passing the given constructor values by parameter name.
     *
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $arguments
     * @return T
     * @throws ArgumentException|BindingException|CircularDependencyException|PluginException|PreferenceConflictException|ReflectionException
     */
    public function make(
        string $class,
        #[SensitiveParameter] array $arguments = [],
    ): object;
}
