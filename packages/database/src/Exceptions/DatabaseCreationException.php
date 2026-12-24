<?php

declare(strict_types=1);

namespace Marko\Database\Exceptions;

use Marko\Core\Exceptions\DetailedExceptionInterface;
use Marko\Core\Exceptions\MarkoException;
use Throwable;

/**
 * Exception thrown when a test database cannot be created.
 */
class DatabaseCreationException extends MarkoException
{
    /**
     * The driver's reason goes into the message: a connection exception keeps the PDO reason in its context.
     * Only the reason is copied, never the configuration, so the password stays out.
     */
    public static function failed(
        string $database,
        Throwable $previous,
    ): self {
        $reason = $previous->getMessage();

        if (
            $previous instanceof DetailedExceptionInterface
            && $previous->getContext() !== ''
        ) {
            $reason .= ' (' . $previous->getContext() . ')';
        }

        return new self(
            message: "Could not create database '$database': $reason",
            context: 'While creating a database for a test run',
            suggestion: 'Grant the database user the right to create databases, or create the database by hand',
            previous: $previous,
        );
    }

    public static function notTesting(
        string $database,
        string $environment,
    ): self {
        return new self(
            message: "Refusing to create database '$database' in the '$environment' environment",
            context: 'While creating a database for a test run',
            suggestion: 'Set APP_ENV=testing in phpunit.xml so test databases are only created by test runs',
        );
    }
}
