<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Repository;

use Closure;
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
use Marko\Database\Repository\Repository;
use RuntimeException;

#[Table('rollback_unit_items')]
class RollbackUnitItem extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $name = '';
}

class RollbackUnitItemRepository extends Repository
{
    protected const string ENTITY_CLASS = RollbackUnitItem::class;
}

/**
 * A connection with transactions that composes TransactionState and does not implement
 * EntityRollbackInterface, like an application's own decorator would.
 */
class RollbackUnitConnection implements ConnectionInterface, TransactionInterface
{
    public int $rollbackCallbacksRegistered = 0;

    private readonly TransactionState $state;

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
        return [];
    }

    public function execute(
        string $sql,
        array $bindings = [],
    ): int {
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
        return '"' . $identifier . '"';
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
        $this->beginTransaction();
        $result = $callback();
        $this->commit();

        return $result;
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
 * A connection that has the interface but no log to give, like a wrapper around a connection without one.
 */
class RollbackUnitNoLogConnection extends RollbackUnitConnection implements EntityRollbackInterface
{
    public function entityRollbackLog(): ?EntityRollbackLog
    {
        return null;
    }
}

describe('Repository rollback on a connection without an entity log', function (): void {
    it('restores entities through afterRollback on a connection without an entity log', function (): void {
        $connection = new RollbackUnitConnection();
        $hydrator = new EntityHydrator();
        $repository = new RollbackUnitItemRepository($connection, new EntityMetadataFactory(), $hydrator);
        $item = new RollbackUnitItem();
        $item->name = 'First';

        $connection->beginTransaction();
        $repository->save($item);
        $item->name = 'Second';
        $repository->save($item);
        $savedId = $item->id;
        $connection->rollback();

        $noLogConnection = new RollbackUnitNoLogConnection();
        $noLogHydrator = new EntityHydrator();
        $noLogRepository = new RollbackUnitItemRepository(
            $noLogConnection,
            new EntityMetadataFactory(),
            $noLogHydrator,
        );
        $noLogItem = new RollbackUnitItem();
        $noLogItem->name = 'First';

        $noLogConnection->beginTransaction();
        $noLogRepository->save($noLogItem);
        $noLogConnection->rollback();

        expect($savedId)->toBe(1)
            ->and($item->id)->toBeNull()
            ->and($hydrator->hasOriginalValues($item))->toBeFalse()
            ->and($item->name)->toBe('Second')
            ->and($noLogItem->id)->toBeNull()
            ->and($noLogHydrator->hasOriginalValues($noLogItem))->toBeFalse();
    });

    it('records nothing outside a transaction', function (): void {
        $connection = new RollbackUnitConnection();
        $repository = new RollbackUnitItemRepository($connection, new EntityMetadataFactory(), new EntityHydrator());
        $item = new RollbackUnitItem();
        $item->name = 'Saved';

        $repository->save($item);
        $item->name = 'Changed';
        $repository->save($item);

        $connection->beginTransaction();
        $connection->rollback();

        expect($connection->rollbackCallbacksRegistered)->toBe(0)
            ->and($item->id)->toBe(1);
    });
});
