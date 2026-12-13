<?php

declare(strict_types=1);

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\StatementInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Exceptions\EntityRowMissingException;
use Marko\Database\ReadWrite\Connection\ReadWriteConnection;
use Marko\Database\ReadWrite\Replica\ReplicaSelectorInterface;
use Marko\Database\Repository\Repository;

#[Table('read_write_missing_row_items')]
class ReadWriteMissingRowItem extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $name;
}

class ReadWriteMissingRowItemRepository extends Repository
{
    protected const string ENTITY_CLASS = ReadWriteMissingRowItem::class;
}

/**
 * One database as the repository sees it: `execute()` reports $affected rows and `query()` answers with $rows.
 */
class ReadWriteMissingRowDatabase implements ConnectionInterface, TransactionInterface
{
    /** @var list<string> */
    public array $statements = [];

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    public function __construct(
        private readonly int $affected = 1,
        private readonly array $rows = [],
    ) {}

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

        return $this->rows;
    }

    public function execute(
        string $sql,
        array $bindings = [],
    ): int {
        $this->statements[] = $sql;

        return $this->affected;
    }

    public function prepare(
        string $sql,
    ): StatementInterface {
        throw new RuntimeException('Not implemented');
    }

    public function lastInsertId(): int
    {
        return 1;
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

    public function beginTransaction(): void {}

    public function commit(): void {}

    public function rollback(): void {}

    public function inTransaction(): bool
    {
        return false;
    }

    public function transactionLevel(): int
    {
        return 0;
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
        $callback();
    }

    public function afterRollback(
        callable $callback,
    ): void {}
}

/**
 * A real ReadWriteConnection over a primary and one replica.
 */
function readWriteMissingRowConnection(
    ReadWriteMissingRowDatabase $primary,
    ReadWriteMissingRowDatabase $replica,
): ReadWriteConnection {
    $selector = new readonly class ($replica) implements ReplicaSelectorInterface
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

    return new ReadWriteConnection($primary, [$replica], $selector);
}

/**
 * A repository and an item of it that was loaded, then renamed.
 *
 * @return array{ReadWriteMissingRowItemRepository, ReadWriteMissingRowItem}
 */
function readWriteMissingRowRepository(
    ReadWriteConnection $connection,
): array {
    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $item = new ReadWriteMissingRowItem();
    $item->id = 5;
    $item->name = 'Original';
    $hydrator->registerOriginalValues($item, $metadataFactory->parse(ReadWriteMissingRowItem::class));
    $item->name = 'Changed';

    return [new ReadWriteMissingRowItemRepository($connection, $metadataFactory, $hydrator), $item];
}

describe('Repository save over a read/write connection', function (): void {
    it('throws when the row is gone from the primary but still on a replica', function (): void {
        $primary = new ReadWriteMissingRowDatabase(affected: 0);
        $replica = new ReadWriteMissingRowDatabase(rows: [['1' => 1]]);
        [$repository, $item] = readWriteMissingRowRepository(readWriteMissingRowConnection($primary, $replica));

        $exception = null;

        try {
            $repository->save($item);
        } catch (EntityRowMissingException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(EntityRowMissingException::class)
            ->and($exception->id)->toBe(5)
            ->and($replica->statements)->toBeEmpty();
    });

    it('does not throw when the row is on the primary but not yet on a replica', function (): void {
        $primary = new ReadWriteMissingRowDatabase(affected: 0, rows: [['1' => 1]]);
        $replica = new ReadWriteMissingRowDatabase();
        [$repository, $item] = readWriteMissingRowRepository(readWriteMissingRowConnection($primary, $replica));

        $repository->save($item);

        expect($primary->statements)->toHaveCount(2)
            ->and($replica->statements)->toBeEmpty();
    });

    it('throws inside a transaction when the row is gone from the primary', function (): void {
        $primary = new ReadWriteMissingRowDatabase(affected: 0);
        $replica = new ReadWriteMissingRowDatabase(rows: [['1' => 1]]);
        $connection = readWriteMissingRowConnection($primary, $replica);
        [$repository, $item] = readWriteMissingRowRepository($connection);

        $exception = null;

        try {
            $connection->transaction(function () use ($repository, $item): void {
                $repository->save($item);
            });
        } catch (EntityRowMissingException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(EntityRowMissingException::class)
            ->and($replica->statements)->toBeEmpty();
    });

    it('checks a made-up key with nothing to write on the primary', function (): void {
        $primary = new ReadWriteMissingRowDatabase();
        $replica = new ReadWriteMissingRowDatabase(rows: [['1' => 1]]);
        $repository = new ReadWriteMissingRowItemRepository(
            readWriteMissingRowConnection($primary, $replica),
            new EntityMetadataFactory(),
            new EntityHydrator(),
        );

        $item = new ReadWriteMissingRowItem();
        $item->id = 999;

        $exception = null;

        try {
            $repository->save($item);
        } catch (EntityRowMissingException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(EntityRowMissingException::class)
            ->and($exception->id)->toBe(999)
            ->and($primary->statements)->toHaveCount(1)
            ->and($replica->statements)->toBeEmpty();
    });
});
