<?php

declare(strict_types=1);

namespace Marko\Database\Testing;

use Marko\Core\Environment\AppEnvironment;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Exceptions\DatabaseCreationException;
use Throwable;

/**
 * The shared steps of a database creator. The environment guard lives here so no driver can skip it.
 */
abstract readonly class AbstractDatabaseCreator implements DatabaseCreatorInterface
{
    public function __construct(
        protected AppEnvironment $appEnvironment,
    ) {}

    /**
     * @throws DatabaseCreationException
     */
    public function createIfMissing(
        DatabaseConfig $config,
    ): bool {
        if (!$this->appEnvironment->isTesting()) {
            throw DatabaseCreationException::notTesting(
                database: $config->database,
                environment: $this->appEnvironment->name(),
            );
        }

        try {
            if ($this->exists($config)) {
                return false;
            }

            $this->create($config);
        } catch (Throwable $throwable) {
            if ($this->createdByAnotherProcess($config)) {
                return false;
            }

            throw DatabaseCreationException::failed(database: $config->database, previous: $throwable);
        }

        return true;
    }

    /**
     * Parallel workers can race to create the same database: the loser's create fails, but the database is there.
     */
    private function createdByAnotherProcess(
        DatabaseConfig $config,
    ): bool {
        try {
            return $this->exists($config);
        } catch (Throwable) {
            // The caller reports the first failure; this check only decides whether it can be ignored.
            return false;
        }
    }

    /**
     * @throws Throwable
     */
    abstract protected function exists(
        DatabaseConfig $config,
    ): bool;

    /**
     * @throws Throwable
     */
    abstract protected function create(
        DatabaseConfig $config,
    ): void;
}
