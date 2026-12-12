<?php

declare(strict_types=1);

namespace Marko\Integration\Fixture\Job;

use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Queue\FailableJobInterface;
use Marko\Queue\Job;
use RuntimeException;
use Throwable;

/**
 * Opens a transaction, writes an authors row inside it and then leaves the
 * transaction open: by throwing, by ending its own database session, or by
 * returning. Its failed() hook writes a marker row, so a test can see that the
 * hook ran on a clean, committed connection.
 */
class TransactionLeakingJob extends Job implements FailableJobInterface
{
    public const string MODE_THROW = 'throw';

    public const string MODE_TERMINATE = 'terminate';

    public const string MODE_RETURN = 'return';

    public const string LEAKED_ROW = 'Leaked inside the open transaction';

    public const string FAILED_MARKER = 'Written by failed()';

    public protected(set) ?int $maxAttempts = 1;

    public function __construct(
        public string $mode,
    ) {}

    public function handle(
        TransactionInterface $transaction,
        ConnectionInterface $connection,
    ): void {
        $transaction->beginTransaction();
        $connection->execute('INSERT INTO authors (name) VALUES (:name)', ['name' => self::LEAKED_ROW]);

        if ($this->mode === self::MODE_THROW) {
            throw new RuntimeException('TransactionLeakingJob threw with its transaction open');
        }

        if ($this->mode === self::MODE_TERMINATE) {
            $connection->query('SELECT pg_terminate_backend(pg_backend_pid())');
            // Reached only when the statement above returned instead of throwing
            $connection->query('SELECT 1');
        }
    }

    public function failed(
        Throwable $exception,
        ConnectionInterface $connection,
    ): void {
        $connection->execute(
            'INSERT INTO authors (name) VALUES (:name)',
            ['name' => self::FAILED_MARKER],
        );
    }
}
