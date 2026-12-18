<?php

declare(strict_types=1);

namespace Marko\Database\Repository;

use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\EntityRollbackInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityRollbackLog;
use Marko\Database\Entity\EntityState;

/**
 * Records what a save did to an entity in the log of the open transaction level, so rolling the
 * level back puts the entity back.
 */
readonly class RollbackTracker
{
    public function __construct(
        private ConnectionInterface $connection,
        private EntityHydrator $hydrator,
    ) {}

    /**
     * Capture an entity before a save assigns anything to it, or null when nothing will be recorded.
     *
     * A save that opens its own transaction (insertBatch) captures before that transaction is open.
     *
     * @param list<string> $propertyNames The properties the save assigns
     */
    public function before(
        Entity $entity,
        array $propertyNames,
        bool $opensTransaction = false,
    ): ?EntityState {
        if (
            !$opensTransaction
            && !$this->inTransaction()
        ) {
            return null;
        }

        return $this->hydrator->captureState($entity, $propertyNames);
    }

    /**
     * Record a finished save, when a transaction is open.
     *
     * @param list<string> $propertyNames
     */
    public function record(
        Entity $entity,
        ?EntityState $before,
        array $propertyNames,
    ): void {
        if (
            $before === null
            || !$this->inTransaction()
        ) {
            return;
        }

        $after = $this->hydrator->captureState($entity, $propertyNames);

        $connectionLog = $this->connection instanceof EntityRollbackInterface
            ? $this->connection->entityRollbackLog()
            : null;

        if ($connectionLog !== null) {
            $connectionLog->record($this->hydrator, $entity, $before, $after);

            return;
        }

        // Without a log on the connection, each save gets its own and puts it back through
        // afterRollback(). Those callbacks run oldest first, and the snapshot versions make that right.
        $log = new EntityRollbackLog();
        $log->record($this->hydrator, $entity, $before, $after);
        $this->connection->afterRollback($log->restore(...));
    }

    /**
     * @phpstan-assert-if-true TransactionInterface $this->connection
     */
    private function inTransaction(): bool
    {
        return $this->connection instanceof TransactionInterface
            && $this->connection->inTransaction();
    }
}
