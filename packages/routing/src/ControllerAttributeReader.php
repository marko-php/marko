<?php

declare(strict_types=1);

namespace Marko\Routing;

use ReflectionClass;
use ReflectionException;
use ReflectionMethod;

/**
 * Finds the attribute protecting a controller action across the controller's class hierarchy.
 *
 * PHP does not inherit attributes, so a #[Preference] subclass or an abstract base's subclass would
 * otherwise lose its parent's protection. The method-level attribute from the nearest class in the
 * chain that declares one wins; otherwise the class-level attribute from the nearest class wins.
 */
class ControllerAttributeReader
{
    /**
     * @template T of object
     *
     * @param class-string $controller
     * @param class-string<T> $attributeClass
     *
     * @return T|null
     *
     * @throws ReflectionException
     */
    public function first(
        string $controller,
        string $action,
        string $attributeClass,
    ): ?object {
        new ReflectionMethod($controller, $action);

        $hierarchy = [];

        for ($class = new ReflectionClass($controller); $class !== false; $class = $class->getParentClass()) {
            $hierarchy[] = $class;
        }

        foreach ($hierarchy as $class) {
            if (!$class->hasMethod($action)) {
                continue;
            }

            $attributes = new ReflectionMethod($class->getName(), $action)->getAttributes($attributeClass);

            if ($attributes !== []) {
                return $attributes[0]->newInstance();
            }
        }

        foreach ($hierarchy as $class) {
            $attributes = $class->getAttributes($attributeClass);

            if ($attributes !== []) {
                return $attributes[0]->newInstance();
            }
        }

        return null;
    }
}
