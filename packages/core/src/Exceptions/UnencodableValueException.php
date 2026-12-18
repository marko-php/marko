<?php

declare(strict_types=1);

namespace Marko\Core\Exceptions;

use JsonException;

/**
 * A value that would be written as JSON with its data lost.
 *
 * It is a JsonException, so code that catches the failures of json_encode() catches it too.
 */
class UnencodableValueException extends JsonException implements DetailedExceptionInterface
{
    public function __construct(
        string $message,
        private readonly string $context,
        private readonly string $suggestion,
    ) {
        parent::__construct($message, JSON_ERROR_UNSUPPORTED_TYPE);
    }

    public static function forObject(
        string $class,
        string $path,
        string $context,
        string $suggestion,
    ): self {
        return new self(
            message: "$class cannot be written as JSON" . ($path === '' ? '' : ", at $path"),
            context: $context,
            suggestion: $suggestion,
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
