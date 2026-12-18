<?php

declare(strict_types=1);

namespace Marko\Core\Exceptions;

use JsonException;

/**
 * A #[Hidden] attribute that cannot do what it says.
 *
 * It is a JsonException, so code that catches the failures of json_encode() catches it too.
 */
class HiddenPropertyException extends JsonException implements DetailedExceptionInterface
{
    public function __construct(
        string $message,
        private readonly string $context,
        private readonly string $suggestion,
    ) {
        parent::__construct($message, JSON_ERROR_UNSUPPORTED_TYPE);
    }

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

    public function getContext(): string
    {
        return $this->context;
    }

    public function getSuggestion(): string
    {
        return $this->suggestion;
    }
}
