<?php

declare(strict_types=1);

namespace Marko\Routing\Exceptions;

use Marko\Config\Exceptions\ConfigException;
use Marko\Core\Exceptions\MarkoException;
use Marko\Errors\Contracts\ErrorReporterInterface;
use Throwable;

/**
 * The configured error reporters cannot run.
 *
 * Its previous exception is the one that should have been reported. It leaves
 * the middleware pipeline in place of that exception, so the mistake in the
 * app is seen instead of hidden.
 */
class ErrorReporterException extends MarkoException
{
    public static function errorsPackageMissing(
        Throwable $previous,
    ): self {
        return new self(
            message: 'routing.error_reporters lists reporters, but marko/errors is not installed',
            context: 'While reporting an unexpected exception. The reporters implement a contract of marko/errors. '
                . 'The exception that should have been reported is the previous exception.',
            suggestion: "Run: composer require marko/errors, or set 'error_reporters' => [] in config/routing.php",
            previous: $previous,
        );
    }

    public static function unknownReporter(
        string $class,
        Throwable $previous,
    ): self {
        return new self(
            message: "Error reporter '$class' does not exist",
            context: 'While reporting an unexpected exception to the classes in routing.error_reporters. '
                . 'The exception that should have been reported is the previous exception.',
            suggestion: "Fix the class name in config/routing.php ('error_reporters' => ['name' => MyReporter::class]), or install the package that provides '$class'",
            previous: $previous,
        );
    }

    public static function reporterNotBuilt(
        string $class,
        Throwable $failure,
        Throwable $previous,
    ): self {
        $failureClass = $failure::class;

        return new self(
            message: "Error reporter '$class' cannot be built",
            context: "The container failed with $failureClass: {$failure->getMessage()}. "
                . 'The exception that should have been reported is the previous exception.',
            suggestion: "Bind the interfaces '$class' needs in a module, or fix its constructor, so the container can build it",
            previous: $previous,
        );
    }

    public static function invalidMap(
        ConfigException $failure,
        Throwable $previous,
    ): self {
        return new self(
            message: 'The setting routing.error_reporters is not a map from a name to a reporter class',
            context: "{$failure->getMessage()} ({$failure->getContext()}). "
                . 'The exception that should have been reported is the previous exception.',
            suggestion: "Set 'error_reporters' in config/routing.php to an array of names and class names, "
                . "e.g. 'error_reporters' => ['my-reporter' => MyReporter::class], not a single string",
            previous: $previous,
        );
    }

    public static function reporterWithoutName(
        mixed $entry,
        Throwable $previous,
    ): self {
        $described = is_string($entry) ? $entry : get_debug_type($entry);

        return new self(
            message: "Entry '$described' in routing.error_reporters is without a name",
            context: 'While reporting an unexpected exception to the entries in routing.error_reporters. '
                . 'Every entry needs a name, because a list would replace the reporters of installed packages '
                . 'instead of merging with them. '
                . 'The exception that should have been reported is the previous exception.',
            suggestion: 'Give every entry a name in config/routing.php, e.g. '
                . "'error_reporters' => ['my-reporter' => MyReporter::class]",
            previous: $previous,
        );
    }

    public static function notAReporter(
        string $class,
        Throwable $previous,
    ): self {
        $contract = ErrorReporterInterface::class;

        return new self(
            message: "'$class' in routing.error_reporters does not implement $contract",
            context: 'While reporting an unexpected exception to the classes in routing.error_reporters. '
                . 'The exception that should have been reported is the previous exception.',
            suggestion: "Make '$class' implement $contract, or remove its name from 'error_reporters' in config/routing.php",
            previous: $previous,
        );
    }
}
