<?php

declare(strict_types=1);

namespace Marko\Routing;

use Composer\Autoload\ClassLoader;
use Error;
use Marko\Core\Exceptions\MarkoException;
use Marko\Routing\Exceptions\RouteException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;

class RouteAttributeReader
{
    /**
     * The attributes on a class or method that are of the given type or extend it, in declaration order.
     *
     * An attribute whose class, or whose parent class, cannot be loaded does not match. Not reporting it
     * here is safe: discoverFromClass() instantiates every attribute of every method that is not
     * disabled, and the class-level check covers the class level.
     *
     * @param class-string $type
     * @return list<ReflectionAttribute>
     */
    public function matching(
        ReflectionClass|ReflectionMethod $element,
        string $type,
    ): array {
        return array_values(array_filter(
            $element->getAttributes(),
            $this->isOfType(?, $type),
        ));
    }

    /**
     * @throws RouteException
     */
    public function assertClassAttributesExist(
        ReflectionClass $class,
    ): void {
        foreach ($class->getAttributes() as $attribute) {
            $missingClass = $attribute->getName();
            $previous = null;

            try {
                if (class_exists($attribute->getName())) {
                    continue;
                }
            } catch (Error $error) {
                $missingClass = MarkoException::extractMissingClass($error) ?? throw $error;
                $previous = $error;
            }

            if ($this->isFromUninstalledMarkoPackage($attribute->getName())) {
                continue;
            }

            throw RouteException::attributeClassNotFound($class->getName(), $missingClass, $previous);
        }
    }

    /**
     * Whether the class is in a Marko namespace that no installed package registers with Composer.
     *
     * Decided from the attribute's own name, never from the missing parent in an Error: the parent is
     * only named the first time a class fails to load.
     */
    private function isFromUninstalledMarkoPackage(
        string $className,
    ): bool {
        if (MarkoException::inferPackageName($className) === null) {
            return false;
        }

        return !array_any(
            ClassLoader::getRegisteredLoaders(),
            fn (ClassLoader $loader): bool => array_any(
                array_keys($loader->getPrefixesPsr4()),
                fn (string $prefix): bool => str_starts_with($className, $prefix),
            ),
        );
    }

    private function isOfType(
        ReflectionAttribute $attribute,
        string $type,
    ): bool {
        try {
            return is_a($attribute->getName(), $type, true);
        } catch (Error $error) {
            if (MarkoException::extractMissingClass($error) === null) {
                throw $error;
            }

            return false;
        }
    }
}
