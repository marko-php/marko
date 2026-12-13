<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Repository;

use Closure;
use Marko\Core\Event\Event;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\StatementInterface;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Events\EntityDeleting;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Database\Repository\Repository;
use RuntimeException;

#[Table('changed_key_delete_items')]
class ChangedKeyDeleteItem extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $name;
}

class ChangedKeyDeleteItemRepository extends Repository
{
    protected const string ENTITY_CLASS = ChangedKeyDeleteItem::class;
}

/**
 * Records every statement.
 */
class ChangedKeyDeleteConnection implements ConnectionInterface
{
    /** @var array<int, array{sql: string, bindings: array<int, mixed>}> */
    public array $statements = [];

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
        $this->statements[] = ['sql' => $sql, 'bindings' => $bindings];

        return [];
    }

    public function execute(
        string $sql,
        array $bindings = [],
    ): int {
        $this->statements[] = ['sql' => $sql, 'bindings' => $bindings];

        return 1;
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
}

class ChangedKeyDeleteDispatcher implements EventDispatcherInterface
{
    /** @var array<int, Event> */
    public array $dispatched = [];

    /** @var (Closure(Event): void)|null */
    public ?Closure $onDispatch = null;

    public function dispatch(
        Event $event,
    ): void {
        $this->dispatched[] = $event;

        if ($this->onDispatch !== null) {
            ($this->onDispatch)($event);
        }
    }
}

/**
 * An item with key 5, snapshotted the way the repository does after loading it. The snapshot lives
 * in the hydrator, so the repository must share it.
 *
 * @return array{item: ChangedKeyDeleteItem, repository: ChangedKeyDeleteItemRepository}
 */
function changedKeyDeleteLoadedItem(
    ChangedKeyDeleteConnection $connection,
    ChangedKeyDeleteDispatcher $dispatcher,
): array {
    $hydrator = new EntityHydrator();
    $metadataFactory = new EntityMetadataFactory();

    $item = new ChangedKeyDeleteItem();
    $item->id = 5;
    $item->name = 'Original';
    $hydrator->registerOriginalValues($item, $metadataFactory->parse(ChangedKeyDeleteItem::class));

    return [
        'item' => $item,
        'repository' => new ChangedKeyDeleteItemRepository(
            $connection,
            $metadataFactory,
            $hydrator,
            eventDispatcher: $dispatcher,
        ),
    ];
}

describe('Repository delete with a changed key', function (): void {
    it('throws for a changed key before EntityDeleting and before any statement', function (): void {
        $connection = new ChangedKeyDeleteConnection();
        $dispatcher = new ChangedKeyDeleteDispatcher();
        ['item' => $item, 'repository' => $repository] = changedKeyDeleteLoadedItem($connection, $dispatcher);
        $item->id = 6;

        $exception = null;

        try {
            $repository->delete($item);
        } catch (RepositoryException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(RepositoryException::class)
            ->and($exception->getMessage())->toContain(ChangedKeyDeleteItem::class)->toContain('id')
            ->and($dispatcher->dispatched)->toBeEmpty()
            ->and($connection->statements)->toBeEmpty();
    });

    it('throws when the key of a loaded entity was set to null before it is deleted', function (): void {
        $connection = new ChangedKeyDeleteConnection();
        $dispatcher = new ChangedKeyDeleteDispatcher();
        ['item' => $item, 'repository' => $repository] = changedKeyDeleteLoadedItem($connection, $dispatcher);
        $item->id = null;

        $exception = null;

        try {
            $repository->delete($item);
        } catch (RepositoryException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(RepositoryException::class)
            ->and($exception->getMessage())->toContain(ChangedKeyDeleteItem::class)->toContain('id')
            ->and($dispatcher->dispatched)->toBeEmpty()
            ->and($connection->statements)->toBeEmpty();
    });

    it('deletes the row that was loaded when an EntityDeleting observer changes the key', function (): void {
        $connection = new ChangedKeyDeleteConnection();
        $dispatcher = new ChangedKeyDeleteDispatcher();
        ['item' => $item, 'repository' => $repository] = changedKeyDeleteLoadedItem($connection, $dispatcher);
        $dispatcher->onDispatch = function (Event $event) use ($item): void {
            if ($event instanceof EntityDeleting) {
                $item->id = 6;
            }
        };

        $repository->delete($item);

        expect($connection->statements)->toHaveCount(1)
            ->and($connection->statements[0]['bindings'])->toBe([5]);
    });
});
