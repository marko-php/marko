<?php

declare(strict_types=1);

namespace Marko\Routing;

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
     * The first error that stopped an attribute class from loading, by attribute name. With
     * require_once the attribute's own file does not report it again, and class_exists() only says false.
     *
     * @var array<string, Error>
     */
    private array $loadErrors = [];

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
     * The error that stopped the attribute class from loading when matching() read it, if one did.
     */
    public function loadError(
        string $attribute,
    ): ?Error {
        return $this->loadErrors[$attribute] ?? null;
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
     * The attribute's instance, once its class and the classes its arguments name are known to load.
     *
     * @param ReflectionAttribute<object> $attribute
     * @throws RouteException
     */
    public function instantiate(
        ReflectionAttribute $attribute,
        string $controller,
        ?string $action,
    ): object {
        $this->assertExists($attribute, $controller, $action);

        return $attribute->newInstance();
    }

    /**
     * @param ReflectionClass<object> $class
     * @throws RouteException
     */
    public function assertClassAttributesExist(
        ReflectionClass $class,
    ): void {
        foreach ($class->getAttributes() as $attribute) {
            $this->assertExists($attribute, $class->getName(), null);
        }
    }

    /**
     * @throws RouteException
     */
    public function assertParameterAttributesExist(
        ReflectionParameter $parameter,
        string $controller,
    ): void {
        foreach ($parameter->getAttributes() as $attribute) {
            $this->assertExists(
                $attribute,
                $controller,
                $parameter->getDeclaringFunction()->getName(),
                $parameter->getName(),
                $parameter->getDeclaringClass()?->getName(),
            );
        }
    }

    /**
     * Throws when the attribute's class, its parent or a class an argument names cannot be loaded.
     * The arguments are evaluated without running the attribute's constructor.
     *
     * @param ReflectionAttribute<object> $attribute
     * @param ?string $declaringController The class that declares the attribute's target, when it is not $controller
     * @throws RouteException
     */
    private function assertExists(
        ReflectionAttribute $attribute,
        string $controller,
        ?string $action,
        ?string $parameter = null,
        ?string $declaringController = null,
    ): void {
        try {
            $exists = class_exists($attribute->getName());
            $missingClass = $attribute->getName();
            $previous = null;
        } catch (Error $error) {
            $missingClass = MarkoException::extractMissingClass($error) ?? throw $error;
            $previous = $error;
            $exists = false;
        }

        if (!$exists) {
            throw RouteException::attributeClassNotFound(
                controller: $controller,
                missingClass: $missingClass,
                previous: $previous,
            );
        }

        try {
            $attribute->getArguments();
        } catch (Error $error) {
            $missingClass = MarkoException::extractMissingClass($error) ?? throw $error;

            throw RouteException::attributeArgumentClassNotFound(
                controller: $declaringController ?? $controller,
                action: $action,
                attribute: $attribute->getName(),
                missingClass: $missingClass,
                previous: $error,
                parameter: $parameter,
            );
        }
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

            $this->loadErrors[$attribute->getName()] ??= $error;

            return false;
        }
    }
}
