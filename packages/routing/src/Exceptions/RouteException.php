<?php

declare(strict_types=1);

namespace Marko\Routing\Exceptions;

use Error;
use Marko\Core\Exceptions\MarkoException;
use Marko\Routing\RouteDefinition;
use ReflectionParameter;
use Throwable;

class RouteException extends MarkoException
{
    public static function classNotFoundDuringDiscovery(
        string $filePath,
        string $missingClass,
        Error $previous,
    ): self {
        $package = self::inferBasePackageName($missingClass);
        $suggestion = $package !== null
            ? "Run: composer require $package"
            : "Ensure the class '$missingClass' is available via Composer autoloading";

        return new self(
            message: "Failed to load controller file: class or interface '$missingClass' not found",
            context: "While discovering routes in '$filePath'. This usually means a required package is missing.",
            suggestion: $suggestion,
            previous: $previous,
        );
    }

    public static function attributeClassNotFound(
        string $controller,
        string $missingClass,
        ?Error $previous = null,
    ): self {
        return new self(
            message: "Attribute class '$missingClass' not found on controller '$controller'",
            context: 'While reading route attributes. This usually means a missing use statement, a misspelled class name or a missing package.',
            suggestion: "Add the missing use statement for the short name of '$missingClass', check its spelling, or install the package that provides it (the missing class can also be the parent of the attribute), or remove the attribute if it is not wanted",
            previous: $previous,
        );
    }

    /**
     * The class has no route that can be read, so it may be a service: the message says method, not controller.
     */
    public static function methodAttributeClassNotFound(
        string $class,
        string $method,
        string $attribute,
    ): self {
        return new self(
            message: "Attribute class '$attribute' not found on method '$class::$method()'",
            context: 'While reading method attributes. A method attribute that cannot be found is ignored by PHP, so the class may have a route that is missing.',
            suggestion: "Check the spelling of '$attribute', create the class, or remove the attribute if it is not wanted",
        );
    }

    public static function methodAttributeParentNotFound(
        string $class,
        string $method,
        string $attribute,
        string $missingClass,
        Error $previous,
    ): self {
        return new self(
            message: "Attribute class '$attribute' on method '$class::$method()' cannot be loaded: it needs '$missingClass', which does not exist",
            context: 'While reading method attributes. A method attribute that cannot be loaded is ignored by PHP, so the class may have a route that is missing.',
            suggestion: "Install the package that provides '$missingClass', fix its name, or remove the attribute if it is not wanted",
            previous: $previous,
        );
    }

    public static function routeAttributeUseLineMissing(
        string $class,
        string $method,
        string $attribute,
        string $routeAttribute,
    ): self {
        return new self(
            message: "Attribute class '$attribute' not found on method '$class::$method()'",
            context: 'While reading method attributes. A method without a route that can be read is ignored by the router.',
            suggestion: "The use line is missing: a short name is looked up in the namespace of the class. Add: use $routeAttribute;",
        );
    }

    /**
     * Without $action the attribute is on the controller class. With $parameter it is on that parameter of $action.
     */
    public static function attributeArgumentClassNotFound(
        string $controller,
        ?string $action,
        string $attribute,
        string $missingClass,
        Error $previous,
        ?string $parameter = null,
    ): self {
        $location = match (true) {
            $action === null => "controller '$controller'",
            $parameter === null => "'$controller::$action()'",
            default => "parameter '\$$parameter' of '$controller::$action()'",
        };

        return new self(
            message: "Class '$missingClass' not found while reading attribute '#[$attribute]' on $location",
            context: 'While reading route attributes. The missing class can also be the parent of the class the argument names.',
            suggestion: "Install the package that provides '$missingClass', or fix its name in the attribute argument",
            previous: $previous,
        );
    }

    public static function ambiguousOverride(
        string $parentClass,
        string $childClass,
        string $method,
    ): self {
        return new self(
            message: "Method '$method' overrides parent but has no #[Route] attribute - unclear if route should be inherited or replaced.",
            context: "Parent: $parentClass::$method(), Child: $childClass::$method()",
            suggestion: "Add #[Route] attribute to explicitly define the route, or use #[InheritRoute] to keep the parent's route configuration.",
        );
    }

    public static function invalidParameter(
        string $path,
        string $parameter,
        string $reason,
    ): self {
        return new self(
            message: "Invalid route parameter '$parameter' in route definition.",
            context: "Path: $path, Error: $reason",
            suggestion: 'Route parameters must use the format {name} or {name:pattern}. Example: {id} or {slug:[a-z-]+}',
        );
    }

    public static function invalidConstraint(
        string $path,
        string $parameter,
        string $constraint,
        string $reason,
    ): self {
        return new self(
            message: "Invalid constraint for route parameter '$parameter': '$constraint'",
            context: "Path: $path, Error: $reason",
            suggestion: 'Write the constraint as a PCRE pattern without delimiters, e.g. {id:\d+} or {slug:[a-z0-9-]+}',
        );
    }

    public static function capturingGroupInConstraint(
        string $path,
        string $parameter,
        string $constraint,
    ): self {
        return new self(
            message: "Constraint for route parameter '$parameter' contains a capturing group: '$constraint'",
            context: "Path: $path",
            suggestion: 'Use a non-capturing group (?:...) instead of (...), e.g. {format:(?:json|xml)}',
        );
    }

    public static function catchAllNotFinal(
        string $path,
        string $parameter,
    ): self {
        return new self(
            message: "Catch-all parameter '$parameter' must be the last segment of the route path",
            context: "Path: $path",
            suggestion: 'Move {' . $parameter . '*} to the end of the path as its own segment, e.g. /files/{' . $parameter . '*}',
        );
    }

    public static function invalidPrefix(
        string $controller,
        string $prefix,
    ): self {
        return new self(
            message: "Route prefix '$prefix' must start with '/'",
            context: "#[RoutePrefix] on $controller",
            suggestion: "Write the prefix as an absolute path, e.g. #[RoutePrefix('/" . ltrim($prefix, '/') . "')]",
        );
    }

    public static function multiplePrefixes(
        string $controller,
    ): self {
        return new self(
            message: "Controller '$controller' has more than one route prefix attribute",
            context: "#[RoutePrefix] or a subclass of it on $controller",
            suggestion: 'Keep one prefix attribute and combine the values in it, for example in a subclass of RoutePrefix that passes both to the parent constructor',
        );
    }

    public static function prefixWithoutValue(
        string $controller,
    ): self {
        return new self(
            message: '#[RoutePrefix] has neither a prefix nor a config key',
            context: "#[RoutePrefix] on $controller",
            suggestion: "Give it a prefix, #[RoutePrefix('/api')], a config key, #[RoutePrefix(config: 'admin.route_prefix')], or both, or remove the attribute",
        );
    }

    public static function configuredPrefixWithoutContainer(
        string $controller,
        string $key,
    ): self {
        return new self(
            message: "Cannot read config key '$key' for #[RoutePrefix]: route discovery was built without a container",
            context: "#[RoutePrefix(config: '$key')] on $controller",
            suggestion: 'Pass the container as the last argument when building RouteDiscovery or RouteCollector by hand, or use a literal prefix',
        );
    }

    public static function configuredPrefixNotAbsolute(
        string $controller,
        string $key,
        string $value,
    ): self {
        return new self(
            message: "Route prefix '$value' from config key '$key' must start with '/'",
            context: "#[RoutePrefix(config: '$key')] on $controller",
            suggestion: "Set '$key' to an absolute path such as '/" . ltrim($value, '/') . "', or '/' for no prefix",
        );
    }

    public static function configuredPrefixHasParameter(
        string $controller,
        string $key,
        string $value,
    ): self {
        return new self(
            message: "Route prefix '$value' from config key '$key' must not contain a route parameter ('{' or '}')",
            context: "#[RoutePrefix(config: '$key')] on $controller",
            suggestion: "Set '$key' to a static path such as '/admin'. A parameter in a config value would not match any controller argument; put it in the literal prefix or the route path instead",
        );
    }

    public static function configuredPrefixInvalidPath(
        string $controller,
        string $key,
        string $value,
        ?Throwable $previous = null,
    ): self {
        return new self(
            message: "Route prefix '$value' from config key '$key' is not a valid URL path",
            context: "#[RoutePrefix(config: '$key')] on $controller",
            suggestion: "Set '$key' to a path with a single leading slash, and write characters a URL cannot hold percent-encoded, for example /caf%C3%A9 instead of /café",
            previous: $previous,
        );
    }

    /**
     * @param array<int, string> $stack
     */
    public static function excludedMiddlewareNotInStack(
        RouteDefinition $route,
        string $middleware,
        array $stack,
    ): self {
        $stackList = $stack === [] ? 'none' : implode(', ', $stack);

        return new self(
            message: "Route excludes middleware '$middleware', which is not in its middleware stack",
            context: "Route: $route->method $route->path ($route->controller::$route->action()). Global and route middleware: $stackList",
            suggestion: 'Check the class name in #[WithoutMiddleware], or remove it: the middleware is not registered as global middleware by any installed module and is not on the route.',
        );
    }

    public static function unboundParameter(
        string $controller,
        string $action,
        string $parameter,
    ): self {
        return new self(
            message: "Controller parameter '$parameter' cannot be bound: it is not a route parameter and does not opt in to request input",
            context: "While dispatching $controller::$action()",
            suggestion: 'Add {' . $parameter . '} to the route path, mark the parameter #[FromQuery], #[FromBody] or #[FromInput] to read it from the request, or give it a default value',
        );
    }

    public static function unexpectedResult(
        string $controller,
        string $action,
        string $type,
    ): self {
        return new self(
            message: "Controller action $controller::$action() returned '$type', which the router cannot turn into a response",
            context: "While dispatching $controller::$action()",
            suggestion: 'Return a Response, a string, or an array (sent as JSON). For an object such as a paginator, return its data, for example with toArray()',
        );
    }

    public static function conflictingInputSources(
        string $controller,
        string $action,
        string $parameter,
    ): self {
        return new self(
            message: "Controller parameter '$parameter' has more than one input attribute",
            context: "While dispatching $controller::$action()",
            suggestion: 'Keep one of #[FromQuery], #[FromBody] or #[FromInput]; use #[FromInput] to read the body with a query-string fallback',
        );
    }

    /**
     * @param list<string> $attributes Class names of the attributes on the parameter
     */
    public static function conflictingParameterAttributes(
        string $controller,
        string $action,
        string $parameter,
        array $attributes,
    ): self {
        $attributeList = implode(', ', $attributes);

        return new self(
            message: "Controller parameter '$parameter' has more than one attribute that supplies its value: $attributeList",
            context: "While reading the attributes of $controller::$action()",
            suggestion: 'Keep one attribute on the parameter: either a parameter attribute that resolves it (a class implementing ResolvesParameterInterface), or one of #[FromQuery], #[FromBody] or #[FromInput]',
        );
    }

    /**
     * For a ResolvesParameterInterface attribute that is used wrongly. The route is optional because
     * resolve() has none.
     */
    public static function invalidParameterAttribute(
        ReflectionParameter $parameter,
        string $attribute,
        string $reason,
        string $suggestion,
        ?RouteDefinition $route = null,
    ): self {
        $context = $route === null
            ? "While resolving {$parameter->getDeclaringClass()?->getName()}::{$parameter->getDeclaringFunction()->getName()}()"
            : "Route: $route->method $route->path ($route->controller::$route->action())";

        return new self(
            message: "#[$attribute] cannot be used on controller parameter '{$parameter->getName()}': $reason",
            context: $context,
            suggestion: $suggestion,
        );
    }

    /**
     * For an overriding action whose parameter lacks the attribute that supplies the value of the
     * same parameter in the action it overrides.
     */
    public static function droppedParameterAttribute(
        ReflectionParameter $parameter,
        string $attribute,
        string $parentClass,
        RouteDefinition $route,
    ): self {
        $controller = $parameter->getDeclaringClass()?->getName();
        $action = $parameter->getDeclaringFunction()->getName();

        return new self(
            message: "Parameter '\${$parameter->getName()}' of $controller::$action() has no #[$attribute], but the action it overrides, $parentClass::$action(), does",
            context: "Route: $route->method $route->path ($route->controller::$route->action()). PHP does not inherit parameter attributes",
            suggestion: "Repeat #[$attribute] on the parameter. To take the value from somewhere else, put another attribute on it that implements ResolvesParameterInterface",
        );
    }

    public static function unsupportedParameterType(
        string $controller,
        string $action,
        string $parameter,
        string $type,
    ): self {
        $suggestion = enum_exists($type)
            ? "Only backed enums can be bound: give '$type' a string or int backing type, or declare the parameter as string or int and build the '$type' value inside the action"
            : "Declare the parameter as int, float, bool, string, array, a backed enum or mixed and build the '$type' value inside the action";

        return new self(
            message: "Controller parameter '$parameter' has type '$type', which cannot be bound from a route or request input value",
            context: "While dispatching $controller::$action()",
            suggestion: $suggestion,
        );
    }

    public static function controllerNotFound(
        string $controller,
        string $path,
    ): self {
        return new self(
            message: "Controller class not found: $controller",
            context: "Route path: $path",
            suggestion: 'Verify the class exists and is properly autoloaded. Check the namespace matches the file location.',
        );
    }

    public static function methodNotFound(
        string $controller,
        string $method,
        string $path,
    ): self {
        return new self(
            message: "Method not found: $method",
            context: "Controller: $controller, Route path: $path",
            suggestion: 'Verify the method exists and is public. Route handler methods must be public.',
        );
    }
}
