<?php

declare(strict_types=1);

namespace Marko\Routing\Attributes;

use Marko\Core\Container\ContainerInterface;
use Marko\Routing\Exceptions\RouteException;
use Marko\Routing\Http\Request;
use Marko\Routing\RouteDefinition;
use ReflectionParameter;
use Throwable;

/**
 * An attribute that supplies the value of the controller parameter it is on.
 */
interface ResolvesParameterInterface
{
    /**
     * Check the attribute against its parameter and route when routes are discovered.
     *
     * Not called on a boot from the discovery cache, so resolve() cannot rely on it.
     *
     * @throws RouteException
     */
    public function validate(
        ReflectionParameter $parameter,
        RouteDefinition $route,
    ): void;

    /**
     * The value for the parameter, passed to the action as it is: the router does not convert it
     * and does not apply the parameter's default or null.
     *
     * @param array<string, mixed> $routeParameters Raw route values keyed by name
     * @throws Throwable
     */
    public function resolve(
        ReflectionParameter $parameter,
        array $routeParameters,
        Request $request,
        ContainerInterface $container,
    ): mixed;
}
