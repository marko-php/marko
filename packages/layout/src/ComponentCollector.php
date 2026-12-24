<?php

declare(strict_types=1);

namespace Marko\Layout;

use Error;
use Marko\Core\Exceptions\MarkoException;
use Marko\Layout\Attributes\Component;
use Marko\Layout\Exceptions\DuplicateComponentException;
use Marko\Layout\Exceptions\LayoutException;
use Marko\Routing\RouteCollection;
use ReflectionClass;
use ReflectionException;

readonly class ComponentCollector
{
    public function __construct(
        private HandleResolver $handleResolver,
        private RouteCollection $routeCollection,
    ) {}

    /**
     * Collect all components from the given class names that match the given handle.
     *
     * @param array<int, class-string> $classNames
     * @throws Error|LayoutException|DuplicateComponentException
     */
    public function collect(
        array $classNames,
        string $handle,
    ): ComponentCollection {
        $collection = new ComponentCollection();

        foreach ($classNames as $className) {
            $definition = $this->discoverFromClass($className);

            if ($definition === null) {
                continue;
            }

            $matches = array_any(
                $definition->handles,
                $this->handleResolver->matches(?, $handle),
            );

            if ($matches) {
                $collection->add($definition);
            }
        }

        return $collection;
    }

    /**
     * Discover a ComponentDefinition from a single class.
     *
     * @param class-string|string $className
     * @throws Error|LayoutException
     */
    public function discoverFromClass(
        string $className,
    ): ?ComponentDefinition {
        try {
            $reflection = new ReflectionClass($className);
        } catch (Error $e) {
            $missingClass = MarkoException::extractMissingClass($e) ?? throw $e;

            throw LayoutException::componentClassNotFound(
                component: $className,
                missingClass: $missingClass,
                previous: $e,
            );
        } catch (ReflectionException $e) {
            throw LayoutException::componentClassNotFound(
                component: $className,
                missingClass: $className,
                previous: $e,
            );
        }

        $attributes = $reflection->getAttributes(Component::class);

        if ($attributes === []) {
            return null;
        }

        try {
            $attribute = $attributes[0]->newInstance();
        } catch (Error $e) {
            $missingClass = MarkoException::extractMissingClass($e) ?? throw $e;

            throw LayoutException::componentArgumentClassNotFound(
                component: $className,
                missingClass: $missingClass,
                previous: $e,
            );
        }

        $handles = $this->resolveHandles($attribute->handle, $className);

        return new ComponentDefinition(
            $className,
            $attribute->template,
            $attribute->slot,
            $handles,
            $attribute->slots,
            $attribute->sortOrder,
            $attribute->before,
            $attribute->after,
        );
    }

    /**
     * Resolve handles from a string or array, including class-reference handles.
     *
     * @param string|array<mixed> $handle
     * @return array<int, string>
     * @throws LayoutException
     */
    private function resolveHandles(
        string|array $handle,
        string $component,
    ): array {
        if (is_string($handle)) {
            return [$handle];
        }

        // Check if it's a class-reference handle: [ClassName::class, 'method']
        if (
            count($handle) === 2
            && is_string($handle[0])
            && is_string($handle[1])
        ) {
            if (class_exists($handle[0])) {
                $resolved = $this->resolveClassReferenceHandle($handle[0], $handle[1]);
                if ($resolved !== null) {
                    return [$resolved];
                }
            } elseif (str_contains($handle[0], '\\')) {
                throw LayoutException::componentArgumentClassNotFound(component: $component, missingClass: $handle[0]);
            }
        }

        /** @var array<int, string> $handles */
        $handles = $handle;

        return $handles;
    }

    /**
     * Resolve a class-reference handle to a string handle via RouteCollection.
     */
    private function resolveClassReferenceHandle(
        string $controllerClass,
        string $action,
    ): ?string {
        foreach ($this->routeCollection->all() as $route) {
            if (
                $route->controller === $controllerClass
                && $route->action === $action
            ) {
                return $this->handleResolver->generate($route->path, $controllerClass, $action);
            }
        }

        return null;
    }
}
