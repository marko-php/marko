<?php

declare(strict_types=1);

namespace Marko\Core\Container;

use Closure;
use Marko\Core\Exceptions\ArgumentException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use SensitiveParameter;
use UnitEnum;

class ArgumentResolver
{
    /**
     * @param ReflectionClass<object> $class
     * @param array<string, mixed> $arguments
     * @param bool $acceptObjects Values come from ObjectFactoryInterface::make(): any object that fits the type is accepted
     * @throws ArgumentException
     */
    public function validate(
        ReflectionClass $class,
        #[SensitiveParameter] array $arguments,
        ?string $inheritedFrom = null,
        bool $acceptObjects = false,
    ): void {
        $constructor = $class->getConstructor();

        if ($constructor === null) {
            throw ArgumentException::noConstructor($class->getName());
        }

        $parameters = [];

        foreach ($constructor->getParameters() as $parameter) {
            $parameters[$parameter->getName()] = $parameter;
        }

        foreach ($arguments as $name => $value) {
            if (!isset($parameters[$name])) {
                if ($inheritedFrom !== null) {
                    throw ArgumentException::unknownInheritedParameter(
                        replacement: $class->getName(),
                        parameter: (string) $name,
                        replacedClass: $inheritedFrom,
                        availableParameters: array_keys($parameters),
                    );
                }

                throw ArgumentException::unknownParameter(
                    class: $class->getName(),
                    parameter: (string) $name,
                    availableParameters: array_keys($parameters),
                );
            }

            $this->validateValue($parameters[$name], $value, $class->getName(), $acceptObjects);
        }
    }

    /**
     * @throws ArgumentException
     */
    public function validateValue(
        ReflectionParameter $parameter,
        #[SensitiveParameter] mixed $value,
        string $class,
        bool $acceptObjects = false,
    ): void {
        if ($parameter->isVariadic()) {
            throw ArgumentException::variadicParameter(class: $class, parameter: $parameter->getName());
        }

        if ($value instanceof Closure) {
            return;
        }

        if (
            $acceptObjects
            && is_object($value)
        ) {
            $this->checkFactoryResult($parameter, $value, $class);

            return;
        }

        if (
            $value === null
            && $parameter->allowsNull()
        ) {
            return;
        }

        $type = $parameter->getType();

        if (!$type instanceof ReflectionNamedType) {
            throw ArgumentException::ambiguousType(
                class: $class,
                parameter: $parameter->getName(),
                type: (string) $type,
            );
        }

        if ($type->isBuiltin()) {
            $this->validateLiteral($parameter, $type->getName(), $value, $class);

            return;
        }

        $this->validateClassName($parameter, $type->getName(), $value, $class, $acceptObjects);
    }

    /**
     * @throws ArgumentException|ContainerExceptionInterface|NotFoundExceptionInterface
     */
    public function resolveValue(
        ReflectionParameter $parameter,
        #[SensitiveParameter] mixed $value,
        string $class,
        ContainerInterface $container,
        bool $acceptObjects = false,
    ): mixed {
        $this->validateValue($parameter, $value, $class, $acceptObjects);

        $type = $parameter->getType();

        if ($value instanceof Closure) {
            return $this->checkFactoryResult($parameter, $value($container), $class);
        }

        if (
            $type instanceof ReflectionNamedType
            && !$type->isBuiltin()
            && is_string($value)
        ) {
            return $container->get($value);
        }

        if (
            $type instanceof ReflectionNamedType
            && $type->getName() === 'float'
            && is_int($value)
        ) {
            return (float) $value;
        }

        return $value;
    }

    /**
     * @throws ArgumentException
     */
    private function checkFactoryResult(
        ReflectionParameter $parameter,
        #[SensitiveParameter] mixed $result,
        string $class,
    ): mixed {
        $type = $parameter->getType();

        if (
            $type !== null
            && !$this->matchesType($type, $result, $parameter)
        ) {
            throw ArgumentException::typeMismatch(
                class: $class,
                parameter: $parameter->getName(),
                expectedType: (string) $type,
                actualType: get_debug_type($result),
            );
        }

        return $result;
    }

    private function matchesType(
        ReflectionType $type,
        #[SensitiveParameter] mixed $value,
        ReflectionParameter $parameter,
    ): bool {
        if ($type instanceof ReflectionUnionType) {
            return array_any(
                $type->getTypes(),
                $this->matchesType(?, $value, $parameter),
            );
        }

        if ($type instanceof ReflectionIntersectionType) {
            return array_all(
                $type->getTypes(),
                $this->matchesType(?, $value, $parameter),
            );
        }

        if (!$type instanceof ReflectionNamedType) {
            return false;
        }

        if (
            $value === null
            && $type->allowsNull()
        ) {
            return true;
        }

        return $this->matchesNamedType($type, $value, $parameter);
    }

    private function matchesNamedType(
        ReflectionNamedType $type,
        #[SensitiveParameter] mixed $value,
        ReflectionParameter $parameter,
    ): bool {
        $name = $type->getName();

        if (!$type->isBuiltin()) {
            $target = in_array($name, ['self', 'static'], true) ? $parameter->getDeclaringClass()?->getName() : $name;

            return $target !== null
                && $value instanceof $target;
        }

        return match ($name) {
            'mixed' => true,
            'string' => is_string($value),
            'int' => is_int($value),
            'float' => is_float($value)
                || is_int($value),
            'bool' => is_bool($value),
            'false' => $value === false,
            'true' => $value === true,
            'null', 'void' => $value === null,
            'array' => is_array($value),
            'object' => is_object($value),
            'iterable' => is_iterable($value),
            'callable' => is_callable($value),
            default => false,
        };
    }

    /**
     * @param bool $runtime A value passed to ObjectFactoryInterface::make(): a string that names no class or
     *                      interface is reported by type only, because it may be a secret
     * @throws ArgumentException
     */
    private function validateClassName(
        ReflectionParameter $parameter,
        string $type,
        #[SensitiveParameter] mixed $value,
        string $class,
        bool $runtime = false,
    ): void {
        if (
            $value instanceof UnitEnum
            && $value instanceof $type
        ) {
            return;
        }

        if (is_object($value)) {
            throw ArgumentException::objectInstance(
                class: $class,
                parameter: $parameter->getName(),
                instanceClass: $value::class,
                enumCase: $value instanceof UnitEnum ? $value->name : null,
            );
        }

        if (
            !is_string($value)
            || (
                $runtime
                && !class_exists($value)
                && !interface_exists($value)
            )
        ) {
            throw ArgumentException::typeMismatch(
                class: $class,
                parameter: $parameter->getName(),
                expectedType: $type,
                actualType: get_debug_type($value),
            );
        }

        if (!is_a($value, $type, true)) {
            throw ArgumentException::classDoesNotSatisfyType(
                class: $class,
                parameter: $parameter->getName(),
                expectedType: $type,
                givenClass: $value,
            );
        }
    }

    /**
     * @throws ArgumentException
     */
    private function validateLiteral(
        ReflectionParameter $parameter,
        string $type,
        #[SensitiveParameter] mixed $value,
        string $class,
    ): void {
        $matches = match ($type) {
            'string' => is_string($value),
            'int' => is_int($value),
            'float' => is_float($value)
                || is_int($value),
            'bool' => is_bool($value),
            'array', 'iterable' => is_array($value),
            default => throw ArgumentException::ambiguousType(
                class: $class,
                parameter: $parameter->getName(),
                type: $type,
            ),
        };

        if (!$matches) {
            throw ArgumentException::typeMismatch(
                class: $class,
                parameter: $parameter->getName(),
                expectedType: $type,
                actualType: get_debug_type($value),
            );
        }
    }
}
