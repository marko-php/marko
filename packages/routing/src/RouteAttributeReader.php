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
     * An attribute whose class, or whose parent class, cannot be loaded does not match. This method does
     * not report it. A caller that decides whether discoverFromClass() runs at all, such as
     * RouteCollector, relies on the type alone, and discoverFromClass() then reports a bad attribute:
     * it reads every attribute of every method that is not disabled. The class-level and parameter
     * checks cover the other two.
     *
     * @param class-string $type
     * @param ReflectionClass<object>|ReflectionMethod|ReflectionParameter $element
     * @return list<ReflectionAttribute<object>>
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
     * Whether the router reads the attribute: false for one from a Marko package that is not installed,
     * which is skipped. Any other attribute whose class cannot be loaded, or whose argument names a
     * class that cannot be loaded, is an error.
     *
     * @param ReflectionAttribute<object> $attribute
     * @throws RouteException
     */
    public function isReadable(
        ReflectionAttribute $attribute,
        string $controller,
        ?string $action,
    ): bool {
        $previous = null;

        try {
            $exists = class_exists($attribute->getName());
        } catch (Error $error) {
            MarkoException::extractMissingClass($error) ?? throw $error;
            $exists = false;
            $previous = $error;
        }

        if ($exists) {
            $this->assertArgumentsLoad($attribute, $controller, $action);

            return true;
        }

        if ($this->isFromUninstalledMarkoPackage($attribute->getName())) {
            return false;
        }

        throw RouteException::attributeClassNotFound($controller, $attribute->getName(), $previous);
    }

    /**
     * @param ReflectionClass<object> $class
     * @throws RouteException
     */
    public function assertClassAttributesExist(
        ReflectionClass $class,
    ): void {
        $this->assertAttributesExist(
            $class->getAttributes(),
            $class->getName(),
            skipUninstalledMarkoPackages: true,
        );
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
        $this->assertAttributesExist(
            $parameter->getAttributes(),
            $controller,
            skipUninstalledMarkoPackages: false,
            declaringController: $parameter->getDeclaringClass()?->getName(),
            action: $parameter->getDeclaringFunction()->getName(),
            parameter: $parameter->getName(),
        );
    }

    /**
     * Evaluates the arguments of an attribute whose class loads, without running its constructor.
     *
     * @param ReflectionAttribute<object> $attribute
     * @throws RouteException When an argument names a class that cannot be loaded
     */
    private function assertArgumentsLoad(
        ReflectionAttribute $attribute,
        string $controller,
        ?string $action,
        ?string $parameter = null,
    ): void {
        try {
            $attribute->getArguments();
        } catch (Error $error) {
            $missingClass = MarkoException::extractMissingClass($error) ?? throw $error;

            throw RouteException::attributeArgumentClassNotFound(
                controller: $controller,
                action: $action,
                attribute: $attribute->getName(),
                missingClass: $missingClass,
                previous: $error,
                parameter: $parameter,
            );
        }
    }

    /**
     * @param array<ReflectionAttribute<object>> $attributes
     * @param ?string $declaringController The class that declares the attributes' target, when it is not $controller
     * @throws RouteException
     */
    private function assertAttributesExist(
        array $attributes,
        string $controller,
        bool $skipUninstalledMarkoPackages,
        ?string $declaringController = null,
        ?string $action = null,
        ?string $parameter = null,
    ): void {
        foreach ($attributes as $attribute) {
            $missingClass = $attribute->getName();
            $previous = null;

            try {
                $exists = class_exists($attribute->getName());
            } catch (Error $error) {
                $missingClass = MarkoException::extractMissingClass($error) ?? throw $error;
                $previous = $error;
                $exists = false;
            }

            if ($exists) {
                $this->assertArgumentsLoad($attribute, $declaringController ?? $controller, $action, $parameter);

                continue;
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

    /**
     * @param ReflectionAttribute<object> $attribute
     */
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
