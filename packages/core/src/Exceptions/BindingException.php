<?php

declare(strict_types=1);

namespace Marko\Core\Exceptions;

use Psr\Container\ContainerExceptionInterface;

class BindingException extends MarkoException implements ContainerExceptionInterface
{
    public static function noImplementation(
        string $interface,
    ): self {
        return new self(
            message: "No implementation bound for interface '$interface'",
            context: "Attempted to resolve `$interface`, but no binding found",
            suggestion: "Register a binding in module.php:\n`'bindings' => ['$interface' => YourImplementation::class]`",
        );
    }

    /**
     * The id names no class or interface the autoloader can find, usually because the
     * package that provides it (often an optional, suggested one) is not installed.
     */
    public static function classNotFound(
        string $class,
        ?string $requiredBy = null,
    ): self {
        $package = self::inferBasePackageName($class);

        return new self(
            message: "Cannot resolve '$class': no class or interface with that name exists",
            context: $requiredBy !== null
                ? "While resolving the constructor dependencies of '$requiredBy'"
                : "Attempted to resolve '$class' from the container",
            suggestion: $package !== null
                ? "'$class' belongs to $package (or one of its drivers), which is not installed."
                    . " Run `composer require $package`, or check the class name for typos"
                : 'Check the class name for typos, or install the package that provides it',
        );
    }

    /**
     * The id is an enum, which cannot be instantiated, and nothing provides a case for it.
     */
    public static function enumCannotBeBuilt(
        string $enum,
        ?string $requiredBy = null,
    ): self {
        return new self(
            message: "Cannot build enum '$enum': an enum cannot be instantiated",
            context: $requiredBy !== null
                ? "While resolving the constructor dependencies of '$requiredBy'"
                : "Attempted to resolve '$enum' from the container",
            suggestion: 'Give the parameter a default case, set it with `arguments` in module.php,'
                . ' or pass it to make() or call()',
        );
    }

    public static function unresolvableParameter(
        string $parameter,
        string $class,
    ): self {
        return new self(
            message: "Cannot resolve parameter '\$$parameter' in class '$class'",
            context: 'Parameter has no type declaration or is a built-in type that cannot be autowired',
            suggestion: "Add a class or interface type hint, or register a factory for '$class'",
        );
    }

    public static function unresolvableCallableParameter(
        string $parameter,
        string $callable,
    ): self {
        return new self(
            message: "Cannot resolve parameter '\$$parameter' in callable '$callable'",
            context: 'Parameter has no type declaration or is a built-in type that cannot be autowired',
            suggestion: 'Add a class or interface type hint to the parameter, or pass a value for it by name',
        );
    }

    /**
     * @param array<int, string> $parameters Names of the callable's parameters
     */
    public static function unknownCallableArgument(
        string $argument,
        string $callable,
        array $parameters,
    ): self {
        $parameterList = $parameters === []
            ? 'none'
            : implode(', ', $parameters);

        return new self(
            message: "Argument '$argument' is not a parameter of callable '$callable'",
            context: 'While passing arguments by name to a container call',
            suggestion: "Use one of the parameter names: $parameterList",
        );
    }
}
