<?php

declare(strict_types=1);

namespace Marko\Layout\Exceptions;

use Error;
use Marko\Core\Exceptions\MarkoException;
use ReflectionException;

class LayoutException extends MarkoException
{
    public static function componentClassNotFound(
        string $component,
        string $missingClass,
        ReflectionException|Error $previous,
    ): self {
        return new self(
            message: "Component class '$component' cannot be loaded: '$missingClass' does not exist",
            context: 'While collecting components.',
            suggestion: "Install the package that provides '$missingClass', or fix the class name or the parent it extends",
            previous: $previous,
        );
    }

    public static function componentArgumentClassNotFound(
        string $component,
        string $missingClass,
        ?Error $previous = null,
    ): self {
        return new self(
            message: "Class '$missingClass' not found while reading the #[Component] attribute of '$component'",
            context: "While collecting components. An argument of the attribute names '$missingClass'.",
            suggestion: "Install the package that provides '$missingClass', or fix its name in the attribute argument",
            previous: $previous,
        );
    }
}
