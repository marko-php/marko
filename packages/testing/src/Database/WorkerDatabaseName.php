<?php

declare(strict_types=1);

namespace Marko\Testing\Database;

use InvalidArgumentException;
use Marko\Database\Schema\IdentifierName;

/**
 * The name of the database one parallel test worker uses: the configured name plus the worker's
 * TEST_TOKEN, so no two workers share a database.
 */
class WorkerDatabaseName
{
    /**
     * @throws InvalidArgumentException When the token leaves no room in the name
     */
    public static function of(
        string $database,
        string $driver,
        string $token,
    ): string {
        $suffix = '_test_' . $token;

        if ($driver === 'sqlite') {
            return self::sqlite($database, $suffix);
        }

        return IdentifierName::derive($database, suffix: $suffix);
    }

    /**
     * An in-memory database is private to its process already, so it keeps its name.
     */
    private static function sqlite(
        string $database,
        string $suffix,
    ): string {
        if (self::isInMemory($database)) {
            return $database;
        }

        $queryAt = str_starts_with($database, 'file:')
            ? strpos($database, '?')
            : false;

        if ($queryAt === false) {
            return self::beforeExtension($database, $suffix);
        }

        return self::beforeExtension(substr($database, 0, $queryAt), $suffix) . substr($database, $queryAt);
    }

    private static function isInMemory(
        string $database,
    ): bool {
        return $database === ':memory:'
            || (
                str_starts_with($database, 'file:')
                && (
                    str_contains($database, ':memory:')
                    || str_contains($database, 'mode=memory')
                )
            );
    }

    /**
     * Only the file name counts: a dot in a directory name is not an extension.
     */
    private static function beforeExtension(
        string $path,
        string $suffix,
    ): string {
        $fileStart = (int) strrpos('/' . $path, '/');
        $dot = strrpos($path, '.');

        if (
            $dot === false
            || $dot <= $fileStart
        ) {
            return $path . $suffix;
        }

        return substr($path, 0, $dot) . $suffix . substr($path, $dot);
    }
}
