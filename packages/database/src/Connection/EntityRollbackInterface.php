<?php

declare(strict_types=1);

namespace Marko\Database\Connection;

use Marko\Database\Entity\EntityRollbackLog;

/**
 * Implemented by connections that keep a log of the entities saved in each open transaction
 * level, so the repository can put them back when the level is rolled back.
 *
 * A connection that composes TransactionState returns the state's log:
 *
 *     return $this->transactionState->entityRollbackLog();
 *
 * A connection that wraps another one returns the log of the connection it writes through.
 *
 * A connection that implements TransactionInterface but not this interface still gets its
 * entities restored: the repository registers one afterRollback() callback per save. That keeps
 * a small callback per save until the transaction ends, and nothing restores the entities when
 * the connection is reset or disconnected, or when an earlier afterRollback() callback throws.
 */
interface EntityRollbackInterface
{
    /**
     * The log of the innermost open transaction level, or null outside a transaction.
     */
    public function entityRollbackLog(): ?EntityRollbackLog;
}
