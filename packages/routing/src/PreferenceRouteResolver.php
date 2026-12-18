<?php

declare(strict_types=1);

namespace Marko\Routing;

use Marko\Config\Exceptions\ConfigException;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Routing\Attributes\DisableRoute;
use Marko\Routing\Attributes\InheritRoute;
use Marko\Routing\Exceptions\RouteException;
use Psr\Container\ContainerExceptionInterface;
use ReflectionClass;
use ReflectionException;

class PreferenceRouteResolver
{
    public function __construct(
        private PreferenceRegistry $preferenceRegistry,
        private RouteDiscovery $routeDiscovery,
        private RouteAttributeReader $attributeReader = new RouteAttributeReader(),
    ) {}

    /**
     * Check if a class is a registered Preference for another class.
     *
     * @param class-string $childClass
     * @param class-string $parentClass
     */
    public function isPreferenceFor(
        string $childClass,
        string $parentClass,
    ): bool {
        $preference = $this->preferenceRegistry->getPreference($parentClass);

        return $preference === $childClass;
    }

    /**
     * Resolve routes for a controller class, handling Preference inheritance.
     *
     * @param class-string $className
     * @return array<RouteDefinition>
     * @throws RouteException|ReflectionException|ConfigException|ContainerExceptionInterface When a method is overridden without a route attribute, or a class cannot be reflected
     */
    public function resolveRoutes(
        string $className,
    ): array {
        $reflection = new ReflectionClass($className);
        $parentClass = $reflection->getParentClass();

        // If no parent, just discover routes normally
        if ($parentClass === false) {
            return $this->routeDiscovery->discoverFromClass($className);
        }

        // Get parent's routes
        $parentRoutes = $this->routeDiscovery->discoverFromClass($parentClass->getName());

        // Get child's own routes
        $childRoutes = $this->routeDiscovery->discoverFromClass($className);

        // For inherited methods (not overridden), use parent route but with child controller
        $resolvedRoutes = [];

        foreach ($parentRoutes as $parentRoute) {
            // Check if child has its own route for this action
            $childHasRoute = array_any(
                $childRoutes,
                fn (RouteDefinition $childRoute): bool => $childRoute->action === $parentRoute->action,
            );

            if (!$childHasRoute) {
                // Check if method is overridden and has DisableRoute
                if ($this->isMethodDisabled($reflection, $parentRoute->action)) {
                    // Route is disabled, don't include it
                    continue;
                }

                // Check if method has InheritRoute - explicitly inherit parent's route
                if ($this->hasInheritRoute($reflection, $parentRoute->action)) {
                    $inherited = $this->routeDiscovery->inheritedActionMiddleware($className, $parentRoute->action);
                    $resolvedRoutes[] = $parentRoute
                        ->withController($className)
                        ->withMiddleware($inherited['middleware'], $inherited['withoutMiddleware']);
                    continue;
                }

                // Check if method is overridden without any route attribute
                if ($this->isMethodOverriddenWithoutRouteAttribute($reflection, $parentRoute->action)) {
                    throw RouteException::ambiguousOverride(
                        parentClass: $parentClass->getName(),
                        childClass: $className,
                        method: $parentRoute->action,
                    );
                }

                // Inherit parent route but use child controller
                $resolvedRoutes[] = $parentRoute->withController($className);
            }
        }

        // Add child's own routes
        foreach ($childRoutes as $childRoute) {
            $resolvedRoutes[] = $childRoute;
        }

        return $resolvedRoutes;
    }

    /**
     * Check if a method has the DisableRoute attribute.
     *
     * @param ReflectionClass<object> $reflection
     */
    private function isMethodDisabled(
        ReflectionClass $reflection,
        string $methodName,
    ): bool {
        if (!$reflection->hasMethod($methodName)) {
            return false;
        }

        $method = $reflection->getMethod($methodName);

        // Only check if method is declared in this class (overridden)
        if ($method->getDeclaringClass()->getName() !== $reflection->getName()) {
            return false;
        }

        return $this->attributeReader->matching($method, DisableRoute::class) !== [];
    }

    /**
     * Check if a method has the InheritRoute attribute.
     *
     * @param ReflectionClass<object> $reflection
     */
    private function hasInheritRoute(
        ReflectionClass $reflection,
        string $methodName,
    ): bool {
        if (!$reflection->hasMethod($methodName)) {
            return false;
        }

        $method = $reflection->getMethod($methodName);

        // Only check if method is declared in this class (overridden)
        if ($method->getDeclaringClass()->getName() !== $reflection->getName()) {
            return false;
        }

        return $this->attributeReader->matching($method, InheritRoute::class) !== [];
    }

    /**
     * Check if a method is overridden in child class without any route attribute.
     *
     * @param ReflectionClass<object> $reflection
     */
    private function isMethodOverriddenWithoutRouteAttribute(
        ReflectionClass $reflection,
        string $methodName,
    ): bool {
        if (!$reflection->hasMethod($methodName)) {
            return false;
        }

        $method = $reflection->getMethod($methodName);

        // Only check if method is declared in this class (overridden)
        if ($method->getDeclaringClass()->getName() !== $reflection->getName()) {
            return false;
        }

        // Method is overridden - it has no route (we already checked) and no DisableRoute
        return true;
    }
}
