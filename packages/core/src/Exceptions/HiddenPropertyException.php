<?php

declare(strict_types=1);

namespace Marko\Core\Exceptions;

/**
 * A #[Hidden] attribute that cannot do what it says.
 *
 * It is a MarkoException and not a JsonException on purpose: code that catches
 * JsonException lets it through, with its own context and suggestion.
 */
class HiddenPropertyException extends MarkoException
{
    public static function missingImport(
        string $class,
        string $property,
        string $attribute,
    ): self {
        return new self(
            message: "#[$attribute] on $class::\$$property is not the Hidden attribute: the class $attribute does not exist, so the property would stay in JSON",
            context: "While reading the hidden properties of $class",
            suggestion: 'Add the import: use Marko\Core\Attributes\Hidden;',
        );
    }

    public static function notInJson(
        string $class,
        string $property,
        string $reason,
    ): self {
        return new self(
            message: "#[Hidden] on $class::\$$property has no effect, because $reason",
            context: "While reading the hidden properties of $class",
            suggestion: "Remove #[Hidden] from \$$property, or make it a public instance property: JSON only ever contains public instance properties",
        );
    }
}
