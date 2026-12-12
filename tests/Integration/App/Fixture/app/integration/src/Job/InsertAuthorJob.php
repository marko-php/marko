<?php

declare(strict_types=1);

namespace Marko\Integration\Fixture\Job;

use Marko\Database\Connection\ConnectionInterface;
use Marko\Queue\Job;

/**
 * Writes an authors row through the database connection the container passes to handle(), so a
 * test can prove the worker's connection is usable when the job runs.
 */
class InsertAuthorJob extends Job
{
    public function __construct(
        public string $name,
    ) {}

    public function handle(
        ConnectionInterface $connection,
    ): void {
        $connection->execute(
            'INSERT INTO authors (name) VALUES (:name)',
            ['name' => $this->name],
        );
    }
}
