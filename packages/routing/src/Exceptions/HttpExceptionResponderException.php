<?php

declare(strict_types=1);

namespace Marko\Routing\Exceptions;

use Marko\Core\Exceptions\MarkoException;
use Marko\Routing\RouteCollection;

/**
 * An #[HttpExceptionResponder] class is declared incorrectly.
 */
class HttpExceptionResponderException extends MarkoException
{
    public static function notAResponder(
        string $className,
    ): self {
        return new self(
            message: "HTTP exception responder '$className' does not implement HttpExceptionResponderInterface",
            context: "'$className' is marked with #[HttpExceptionResponder], so the ExceptionRenderer would call its respond() method",
            suggestion: "Implement Marko\\Routing\\Http\\HttpExceptionResponderInterface on '$className', or remove the #[HttpExceptionResponder] attribute",
        );
    }

    public static function unknownExceptionClass(
        string $className,
        string $exceptionClass,
    ): self {
        return new self(
            message: "HTTP exception responder '$className' filters on '$exceptionClass', which is not an existing class or interface",
            context: "While reading the exception: filter of #[HttpExceptionResponder] on '$className'",
            suggestion: 'Use the fully qualified name of an existing exception class, for example exception: HttpException::class, and check the spelling and the use statement',
        );
    }

    public static function emptyFilter(
        string $className,
        string $filter,
    ): self {
        return new self(
            message: "HTTP exception responder '$className' has an empty $filter: filter",
            context: "While reading the $filter: filter of #[HttpExceptionResponder] on '$className'; an empty list or an empty string would match nothing",
            suggestion: "Leave the $filter: argument out to answer every case, or list at least one non-empty value (use '/' for the home page)",
        );
    }

    public static function unknownMethod(
        string $className,
        string $method,
    ): self {
        $valid = implode(', ', RouteCollection::METHOD_ORDER);

        return new self(
            message: "HTTP exception responder '$className' filters on '$method', which is not a supported HTTP method",
            context: "While reading the method: filter of #[HttpExceptionResponder] on '$className'; methods are case-sensitive",
            suggestion: "Use one of the upper-case methods: $valid",
        );
    }

    public static function notAnHttpException(
        string $className,
        string $exceptionClass,
    ): self {
        return new self(
            message: "HTTP exception responder '$className' filters on '$exceptionClass', which does not implement Marko\\Core\\Exceptions\\HttpExceptionInterface",
            context: "While reading the exception: filter of #[HttpExceptionResponder] on '$className'; responders are only asked about HTTP exceptions",
            suggestion: 'Filter on a class or interface that implements HttpExceptionInterface, such as Marko\\Routing\\Exceptions\\HttpException',
        );
    }
}
