<?php

declare(strict_types=1);

namespace Marko\Database\Testing;

use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Exceptions\DatabaseCreationException;

/**
 * Creates the database a test run needs. For tests only: it throws outside a testing environment.
 */
interface DatabaseCreatorInterface
{
    /**
     * @return bool True when this call created the database, false when it already existed
     *
     * @throws DatabaseCreationException
     */
    public function createIfMissing(
        DatabaseConfig $config,
    ): bool;
}
