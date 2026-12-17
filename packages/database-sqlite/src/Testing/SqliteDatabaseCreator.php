<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Testing;

use Marko\Core\Support\StreamContext;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Testing\AbstractDatabaseCreator;
use StreamException;

/**
 * Creates the SQLite database file a test run needs, with its directory.
 *
 * It does not look at `sqlite.create_if_missing`: that option guards the application's connection, and a test
 * run creates its own file on purpose.
 */
readonly class SqliteDatabaseCreator extends AbstractDatabaseCreator
{
    protected function exists(
        DatabaseConfig $config,
    ): bool {
        $path = $config->database;

        return $path === ':memory:'
            || str_starts_with($path, 'file:')
            || file_exists($path);
    }

    /**
     * @throws StreamException
     */
    protected function create(
        DatabaseConfig $config,
    ): void {
        $directory = dirname($config->database);

        if (!is_dir($directory)) {
            try {
                mkdir($directory, 0775, true, StreamContext::throwing());
            } catch (StreamException $exception) {
                // Parallel workers share the directory, and another one may have made it just now.
                if (!is_dir($directory)) {
                    throw $exception;
                }
            }
        }

        file_put_contents($config->database, '', context: StreamContext::throwing());
    }
}
