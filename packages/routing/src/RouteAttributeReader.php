<?php

declare(strict_types=1);

namespace Marko\Routing;

use Composer\Autoload\ClassLoader;
use Error;
use Marko\Core\Exceptions\MarkoException;
use Marko\Routing\Attributes\InputSource;
use Marko\Routing\Attributes\ResolvesParameterInterface;
use Marko\Routing\Exceptions\RouteException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;

class RouteAttributeReader
{
    /**
     * The attributes on a class, method or parameter that are of the given type or extend it, in declaration order.
     *
     * An attribute whose class, or whose parent class, cannot be loaded does not match. Not reporting it
     * here is safe: discoverFromClass() instantiates every attribute of every method that is not
     * disabled, and the class-level and parameter checks cover the other two.
     *
     * @param class-string $type
     * @return list<ReflectionAttribute>
     */
    public function matching(
        ReflectionClass|ReflectionMethod|ReflectionParameter $element,
        string $type,
    ): array {
        return array_values(array_filter(
            $element->getAttributes(),
            $this->isOfType(?, $type),
        ));
    }

    /**
     * The attribute on a controller parameter that supplies its value, if there is one.
     *
     * @throws RouteException When the parameter has another attribute that supplies its value
     */
    public function parameterResolver(
        ReflectionParameter $parameter,
        string $controller,
        string $action,
    ): ?ResolvesParameterInterface {
        $resolvers = $this->matching($parameter, ResolvesParameterInterface::class);

        if ($resolvers === []) {
            return null;
        }

        $suppliers = [...$resolvers, ...$this->matching($parameter, InputSource::class)];

        if (count($suppliers) > 1) {
            throw RouteException::conflictingParameterAttributes(
                controller: $controller,
                action: $action,
                parameter: $parameter->getName(),
                attributes: array_map(
                    fn (ReflectionAttribute $attribute): string => $attribute->getName(),
                    $suppliers,
                ),
            );
        }

        return $resolvers[0]->newInstance();
    }

    /**
     * @throws RouteException
     */
    public function assertClassAttributesExist(
        ReflectionClass $class,
    ): void {
        $this->assertAttributesExist($class->getAttributes(), $class->getName(), skipUninstalledMarkoPackages: true);
    }

    /**
     * Unlike a class, a parameter gets no exception for an attribute of an uninstalled Marko package:
     * PHP ignores the attribute, and the parameter would be bound without it.
     *
     * @throws RouteException
     */
    public function assertParameterAttributesExist(
        ReflectionParameter $parameter,
        string $controller,
    ): void {
        $this->assertAttributesExist($parameter->getAttributes(), $controller, skipUninstalledMarkoPackages: false);
    }

    /**
     * @param array<ReflectionAttribute> $attributes
     * @throws RouteException
     */
    private function assertAttributesExist(
        array $attributes,
        string $controller,
        bool $skipUninstalledMarkoPackages,
    ): void {
        foreach ($attributes as $attribute) {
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

            if (
                $skipUninstalledMarkoPackages
                && $this->isFromUninstalledMarkoPackage($attribute->getName())
            ) {
                continue;
            }

            throw RouteException::attributeClassNotFound($controller, $missingClass, $previous);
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
