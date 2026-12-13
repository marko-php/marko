<?php

declare(strict_types=1);

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\EntityRollbackInterface;
use Marko\Database\Connection\StatementInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\Connection\TransactionState;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Entity\EntityRollbackLog;
use Marko\Database\ReadWrite\Connection\ReadWriteConnection;
use Marko\Database\ReadWrite\Replica\ReplicaSelectorInterface;
use Marko\Database\Repository\Repository;

#[Table('read_write_rollback_items')]
class ReadWriteRollbackItem extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $name = '';
}

class ReadWriteRollbackItemRepository extends Repository
{
    protected const string ENTITY_CLASS = ReadWriteRollbackItem::class;
}

/**
 * A write connection with real transaction levels (it composes TransactionState) and no entity log.
 */
class ReadWriteRollbackDatabase implements ConnectionInterface, TransactionInterface
{
    /** @var list<string> */
    public array $statements = [];

    public int $rollbackCallbacksRegistered = 0;

    protected readonly TransactionState $state;

    private int $lastId = 0;

    public function __construct()
    {
        $this->state = new TransactionState();
    }

    public function connect(): void {}

    public function disconnect(): void {}

    public function isConnected(): bool
    {
        return true;
    }

    public function query(
        string $sql,
        array $bindings = [],
    ): array {
        $this->statements[] = $sql;

        return [];
    }

    public function execute(
        string $sql,
        array $bindings = [],
    ): int {
        $this->statements[] = $sql;

        if (str_starts_with($sql, 'INSERT')) {
            $this->lastId++;
        }

        return 1;
    }

    public function prepare(
        string $sql,
    ): StatementInterface {
        throw new RuntimeException('Not implemented');
    }

    public function lastInsertId(): int
    {
        return $this->lastId;
    }

    public function driverName(): string
    {
        return 'sqlite';
    }

    public function supportsReturning(): bool
    {
        return false;
    }

    public function quoteIdentifier(
        string $identifier,
    ): string {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    public function beginTransaction(): void
    {
        $this->state->begin();
    }

    public function commit(): void
    {
        $this->state->commit();
    }

    public function rollback(): void
    {
        $this->state->rollback();
    }

    public function inTransaction(): bool
    {
        return $this->state->level() > 0;
    }

    public function transactionLevel(): int
    {
        return $this->state->level();
    }

    public function transaction(
        callable $callback,
        int $attempts = 1,
        int|Closure|null $backoff = null,
    ): mixed {
        return $callback();
    }

    public function afterCommit(
        callable $callback,
    ): void {
        $this->state->afterCommit($callback);
    }

    public function afterRollback(
        callable $callback,
    ): void {
        $this->rollbackCallbacksRegistered++;
        $this->state->afterRollback($callback);
    }
}

/**
 * The same write connection, handing out the log of its transaction state.
 */
class ReadWriteRollbackLoggingDatabase extends ReadWriteRollbackDatabase implements EntityRollbackInterface
{
    public function entityRollbackLog(): ?EntityRollbackLog
    {
        return $this->state->entityRollbackLog();
    }
}

function readWriteRollbackConnection(
    ReadWriteRollbackDatabase $write,
): ReadWriteConnection {
    $selector = new readonly class ($write) implements ReplicaSelectorInterface
    {
        public function __construct(
            private ConnectionInterface $replica,
        ) {}

        public function select(
            array $replicas,
        ): ConnectionInterface {
            return $this->replica;
        }
    };

    return new ReadWriteConnection($write, [], $selector);
}

describe('Repository rollback over a read/write connection', function (): void {
    it('inserts an entity again after its transaction was rolled back', function (): void {
        $write = new ReadWriteRollbackLoggingDatabase();
        $connection = readWriteRollbackConnection($write);
        $repository = new ReadWriteRollbackItemRepository(
            $connection,
            new EntityMetadataFactory(),
            new EntityHydrator(),
        );
        $item = new ReadWriteRollbackItem();
        $item->name = 'Item';

        $connection->beginTransaction();
        $repository->save($item);
        $connection->rollback();
        $keyAfterRollback = $item->id;

        $repository->save($item);

        $inserts = array_filter($write->statements, fn (string $sql): bool => str_starts_with($sql, 'INSERT'));

        expect($keyAfterRollback)->toBeNull()
            ->and($item->id)->toBe(2)
            ->and($inserts)->toHaveCount(2)
            ->and($write->rollbackCallbacksRegistered)->toBe(0);
    });

    it('returns the entity log of the write connection', function (): void {
        $write = new ReadWriteRollbackLoggingDatabase();
        $connection = readWriteRollbackConnection($write);

        $outside = $connection->entityRollbackLog();
        $connection->beginTransaction();
        $inside = $connection->entityRollbackLog();
        $connection->rollback();

        expect($connection)->toBeInstanceOf(EntityRollbackInterface::class)
            ->and($outside)->toBeNull()
            ->and($inside)->toBeInstanceOf(EntityRollbackLog::class);

        $connection->beginTransaction();

        expect($connection->entityRollbackLog())->toBe($write->entityRollbackLog());

        $connection->rollback();
    });

    it('has no entity log when the write connection has none', function (): void {
        $connection = readWriteRollbackConnection(new ReadWriteRollbackDatabase());

        $connection->beginTransaction();
        $log = $connection->entityRollbackLog();
        $connection->rollback();

        expect($log)->toBeNull();
    });
});
