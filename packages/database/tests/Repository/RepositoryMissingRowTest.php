<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Repository;

use Closure;
use Marko\Core\Event\Event;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Database\Attributes\Cast;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\PrimaryReadInterface;
use Marko\Database\Connection\StatementInterface;
use Marko\Database\Entity\Cast\EquatableCastInterface;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Entity\PropertyMetadata;
use Marko\Database\Events\EntityUpdated;
use Marko\Database\Events\EntityUpdating;
use Marko\Database\Exceptions\EntityRowMissingException;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Database\Repository\Repository;
use RuntimeException;

#[Table('missing_row_items')]
class MissingRowItem extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $name;
}

class MissingRowItemRepository extends Repository
{
    protected const string ENTITY_CLASS = MissingRowItem::class;
}

#[Table('missing_row_slugs')]
class MissingRowSlug extends Entity
{
    #[Column(primaryKey: true, length: 20)]
    public string $code;

    #[Column]
    public string $name;
}

class MissingRowSlugRepository extends Repository
{
    protected const string ENTITY_CLASS = MissingRowSlug::class;
}

#[Table('missing_row_bare')]
class MissingRowBare extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;
}

class MissingRowBareRepository extends Repository
{
    protected const string ENTITY_CLASS = MissingRowBare::class;
}

readonly class MissingRowKey
{
    public function __construct(
        public string $value,
    ) {}
}

class MissingRowKeyCast implements EquatableCastInterface
{
    public function toPhp(
        mixed $value,
        PropertyMetadata $meta,
    ): MissingRowKey {
        return new MissingRowKey($value);
    }

    public function toDatabase(
        mixed $value,
        PropertyMetadata $meta,
    ): string {
        return $value->value;
    }

    public function equals(
        mixed $a,
        mixed $b,
        PropertyMetadata $meta,
    ): bool {
        return $a->value === $b->value;
    }
}

#[Table('missing_row_keyed')]
class MissingRowKeyed extends Entity
{
    #[Column(primaryKey: true, type: 'varchar', length: 20)]
    #[Cast(MissingRowKeyCast::class)]
    public MissingRowKey $id;

    #[Column]
    public string $name;
}

class MissingRowKeyedRepository extends Repository
{
    protected const string ENTITY_CLASS = MissingRowKeyed::class;
}

/**
 * Records every statement. `execute()` returns $affected and `query()` returns $rows, both set by the test.
 */
class MissingRowConnection implements ConnectionInterface
{
    /** @var array<int, array{type: string, sql: string, bindings: array<int, mixed>}> */
    public array $statements = [];

    public string $driver = 'sqlite';

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    public function __construct(
        public int $affected = 1,
        private readonly array $rows = [],
    ) {}

    /**
     * @return array<int, array{type: string, sql: string, bindings: array<int, mixed>}>
     */
    public function ofType(
        string $type,
    ): array {
        return array_values(array_filter(
            $this->statements,
            fn (array $statement): bool => $statement['type'] === $type,
        ));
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
        $this->statements[] = ['type' => 'query', 'sql' => $sql, 'bindings' => $bindings];

        return $this->rows;
    }

    public function execute(
        string $sql,
        array $bindings = [],
    ): int {
        $this->statements[] = ['type' => 'execute', 'sql' => $sql, 'bindings' => $bindings];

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
        return $this->driver;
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

/**
 * A connection with replicas whose onPrimary() is not sticky: a read is on the primary only inside the callback.
 */
class MissingRowReplicaConnection extends MissingRowConnection implements PrimaryReadInterface
{
    public bool $onPrimary = false;

    /** @var array<int, bool> */
    public array $readsOnPrimary = [];

    public function query(
        string $sql,
        array $bindings = [],
    ): array {
        $this->readsOnPrimary[] = $this->onPrimary;

        return parent::query($sql, $bindings);
    }

    public function onPrimary(
        callable $callback,
    ): mixed {
        $this->onPrimary = true;

        try {
            return $callback();
        } finally {
            $this->onPrimary = false;
        }
    }
}

class MissingRowDispatcher implements EventDispatcherInterface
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
 * Take the snapshot the repository takes after loading or saving an entity.
 */
function missingRowSnapshot(
    EntityHydrator $hydrator,
    Entity $entity,
): void {
    $hydrator->registerOriginalValues($entity, (new EntityMetadataFactory())->parse($entity::class));
}

/**
 * The snapshot lives in the hydrator, so the repository must share the hydrator that took it.
 */
function missingRowRepository(
    string $repositoryClass,
    ConnectionInterface $connection,
    EntityHydrator $hydrator,
    ?EventDispatcherInterface $dispatcher = null,
): Repository {
    return new $repositoryClass($connection, new EntityMetadataFactory(), $hydrator, null, $dispatcher);
}

describe('Repository save with a changed key or a missing row', function (): void {
    it('throws for a changed key before any event or statement', function (): void {
        $connection = new MissingRowConnection();
        $dispatcher = new MissingRowDispatcher();
        $hydrator = new EntityHydrator();
        $repository = missingRowRepository(MissingRowItemRepository::class, $connection, $hydrator, $dispatcher);

        $item = new MissingRowItem();
        $item->id = 5;
        $item->name = 'Original';
        missingRowSnapshot($hydrator, $item);
        $item->id = 6;
        $item->name = 'Changed';

        $exception = null;

        try {
            $repository->save($item);
        } catch (RepositoryException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(RepositoryException::class)
            ->and($exception->getMessage())->toContain(MissingRowItem::class)->toContain('id')
            ->and($exception->getSuggestion())->toContain('query builder')->toContain('clone')
            ->and($dispatcher->dispatched)->toBeEmpty()
            ->and($connection->statements)->toBeEmpty();
    });

    it('throws when an EntityUpdating observer changes the key', function (): void {
        $connection = new MissingRowConnection();
        $dispatcher = new MissingRowDispatcher();
        $hydrator = new EntityHydrator();
        $repository = missingRowRepository(MissingRowItemRepository::class, $connection, $hydrator, $dispatcher);

        $item = new MissingRowItem();
        $item->id = 5;
        $item->name = 'Original';
        missingRowSnapshot($hydrator, $item);
        $item->name = 'Changed';
        $dispatcher->onDispatch = function (Event $event) use ($item): void {
            if ($event instanceof EntityUpdating) {
                $item->id = 6;
            }
        };

        $exception = null;

        try {
            $repository->save($item);
        } catch (RepositoryException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(RepositoryException::class)
            ->and($exception->getMessage())->toContain(MissingRowItem::class)->toContain('id')
            ->and($connection->statements)->toBeEmpty();
    });

    it('names the missing row of an entity whose key has a cast', function (): void {
        $connection = new MissingRowConnection(affected: 0);
        $hydrator = new EntityHydrator();
        $repository = missingRowRepository(MissingRowKeyedRepository::class, $connection, $hydrator);

        $entity = new MissingRowKeyed();
        $entity->id = new MissingRowKey('a');
        $entity->name = 'Original';
        missingRowSnapshot($hydrator, $entity);
        $entity->name = 'Changed';

        $exception = null;

        try {
            $repository->save($entity);
        } catch (RepositoryException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(EntityRowMissingException::class)
            ->and($exception->entityClass)->toBe(MissingRowKeyed::class)
            ->and($exception->id)->toBe('a')
            ->and($exception->getMessage())->toContain(MissingRowKeyed::class)->toContain('a')
            ->and($connection->ofType('query')[0]['bindings'])->toBe([$entity->id]);
    });

    it('throws for a changed string key', function (): void {
        $connection = new MissingRowConnection();
        $hydrator = new EntityHydrator();
        $repository = missingRowRepository(MissingRowSlugRepository::class, $connection, $hydrator);

        $slug = new MissingRowSlug();
        $slug->code = 'a';
        $slug->name = 'Original';
        missingRowSnapshot($hydrator, $slug);
        $slug->code = 'b';
        $slug->name = 'Changed';

        $exception = null;

        try {
            $repository->save($slug);
        } catch (RepositoryException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(RepositoryException::class)
            ->and($exception->getMessage())->toContain(MissingRowSlug::class)->toContain('code')
            ->and($connection->statements)->toBeEmpty();
    });

    it('does not treat a key missing from the snapshot as changed', function (): void {
        $connection = new MissingRowConnection();
        $hydrator = new EntityHydrator();
        $repository = missingRowRepository(MissingRowSlugRepository::class, $connection, $hydrator);

        $slug = new MissingRowSlug();
        $slug->name = 'Original';
        missingRowSnapshot($hydrator, $slug);
        $slug->code = 'a';
        $slug->name = 'Changed';

        $repository->save($slug);

        expect($connection->ofType('execute'))->toHaveCount(1)
            ->and($connection->ofType('execute')[0]['bindings'])->toBe(['Changed', 'a']);
    });

    it('does not treat an equal key object as changed', function (): void {
        $connection = new MissingRowConnection();
        $hydrator = new EntityHydrator();
        $repository = missingRowRepository(MissingRowKeyedRepository::class, $connection, $hydrator);

        $entity = new MissingRowKeyed();
        $entity->id = new MissingRowKey('a');
        $entity->name = 'Original';
        missingRowSnapshot($hydrator, $entity);
        $entity->id = new MissingRowKey('a');
        $entity->name = 'Changed';

        $repository->save($entity);
        $entity->id = new MissingRowKey('b');
        $entity->name = 'Changed again';

        $exception = null;

        try {
            $repository->save($entity);
        } catch (RepositoryException $caught) {
            $exception = $caught;
        }

        expect($connection->ofType('execute'))->toHaveCount(1)
            ->and($exception)->toBeInstanceOf(RepositoryException::class)
            ->and($exception->getMessage())->toContain(MissingRowKeyed::class)->toContain('id');
    });

    it('runs no extra query when the update reports an affected row', function (): void {
        $connection = new MissingRowConnection();
        $hydrator = new EntityHydrator();
        $repository = missingRowRepository(MissingRowItemRepository::class, $connection, $hydrator);

        $item = new MissingRowItem();
        $item->id = 5;
        $item->name = 'Original';
        missingRowSnapshot($hydrator, $item);
        $item->name = 'Changed';

        $repository->save($item);

        expect($connection->ofType('execute'))->toHaveCount(1)
            ->and($connection->ofType('query'))->toBeEmpty();
    });

    it('does not throw when the update reports no affected row but the row exists', function (): void {
        $connection = new MissingRowConnection(affected: 0, rows: [['1' => 1]]);
        $hydrator = new EntityHydrator();
        $repository = missingRowRepository(MissingRowItemRepository::class, $connection, $hydrator);

        $item = new MissingRowItem();
        $item->id = 5;
        $item->name = 'Original';
        missingRowSnapshot($hydrator, $item);
        $item->name = 'Changed';

        $repository->save($item);
        $afterFirstSave = count($connection->statements);
        $repository->save($item);

        expect($connection->ofType('query'))->toHaveCount(1)
            ->and($connection->ofType('query')[0]['sql'])->toBe('SELECT 1 FROM "missing_row_items" WHERE "id" = ?')
            ->and($connection->ofType('query')[0]['bindings'])->toBe([5])
            ->and($connection->statements)->toHaveCount($afterFirstSave);
    });

    it(
        'throws an EntityRowMissingException with the entity class and key when the row does not exist',
        function (): void {
            $connection = new MissingRowConnection(affected: 0);
            $hydrator = new EntityHydrator();
            $repository = missingRowRepository(MissingRowItemRepository::class, $connection, $hydrator);

            $item = new MissingRowItem();
            $item->id = 5;
            $item->name = 'Original';
            missingRowSnapshot($hydrator, $item);
            $item->name = 'Changed';

            $exception = null;

            try {
                $repository->save($item);
            } catch (RepositoryException $caught) {
                $exception = $caught;
            }

            expect($exception)->toBeInstanceOf(EntityRowMissingException::class)
                ->and($exception->entityClass)->toBe(MissingRowItem::class)
                ->and($exception->id)->toBe(5)
                ->and($exception->getMessage())->toContain(MissingRowItem::class)->toContain('5')
                ->and($exception->getSuggestion())->toContain('deleted')->not->toContain('rolled back');
        },
    );

    it('does not dispatch EntityUpdated when the row does not exist', function (): void {
        $connection = new MissingRowConnection(affected: 0);
        $dispatcher = new MissingRowDispatcher();
        $hydrator = new EntityHydrator();
        $repository = missingRowRepository(MissingRowItemRepository::class, $connection, $hydrator, $dispatcher);

        $item = new MissingRowItem();
        $item->id = 5;
        $item->name = 'Original';
        missingRowSnapshot($hydrator, $item);
        $item->name = 'Changed';

        try {
            $repository->save($item);
        } catch (EntityRowMissingException) {
        }

        $types = array_map(fn (Event $event): string => $event::class, $dispatcher->dispatched);

        expect($types)->toBe([EntityUpdating::class])
            ->not->toContain(EntityUpdated::class);
    });

    it('keeps the changes dirty when the row does not exist', function (): void {
        $connection = new MissingRowConnection(affected: 0);
        $hydrator = new EntityHydrator();
        $repository = missingRowRepository(MissingRowItemRepository::class, $connection, $hydrator);

        $item = new MissingRowItem();
        $item->id = 5;
        $item->name = 'Original';
        missingRowSnapshot($hydrator, $item);
        $item->name = 'Changed';

        try {
            $repository->save($item);
        } catch (EntityRowMissingException) {
        }

        $connection->affected = 1;
        $repository->save($item);

        expect($connection->ofType('execute'))->toHaveCount(2)
            ->and($connection->ofType('execute')[1]['bindings'])->toBe(['Changed', 5]);
    });

    it('checks for the row on the primary of a connection with replicas', function (): void {
        $connection = new MissingRowReplicaConnection(affected: 0);
        $hydrator = new EntityHydrator();
        $repository = missingRowRepository(MissingRowItemRepository::class, $connection, $hydrator);

        $item = new MissingRowItem();
        $item->id = 5;
        $item->name = 'Original';
        missingRowSnapshot($hydrator, $item);
        $item->name = 'Changed';

        $exception = null;

        try {
            $repository->save($item);
        } catch (RepositoryException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(EntityRowMissingException::class)
            ->and($connection->readsOnPrimary)->toBe([true]);
    });

    it('locks the row it checks on the mysql driver only', function (): void {
        $checkSql = function (string $driver, bool $nothingToWrite): string {
            $connection = new MissingRowConnection(affected: 0);
            $connection->driver = $driver;
            $hydrator = new EntityHydrator();

            if ($nothingToWrite) {
                $repository = missingRowRepository(MissingRowBareRepository::class, $connection, $hydrator);
                $entity = new MissingRowBare();
                $entity->id = 5;
            } else {
                $repository = missingRowRepository(MissingRowItemRepository::class, $connection, $hydrator);
                $entity = new MissingRowItem();
                $entity->id = 5;
                $entity->name = 'Original';
                missingRowSnapshot($hydrator, $entity);
                $entity->name = 'Changed';
            }

            try {
                $repository->save($entity);
            } catch (EntityRowMissingException) {
            }

            return $connection->ofType('query')[0]['sql'];
        };

        expect($checkSql('mysql', false))->toEndWith(' FOR UPDATE')
            ->and($checkSql('mysql', true))->toEndWith(' FOR UPDATE')
            ->and($checkSql('sqlite', false))->not->toContain('FOR UPDATE')
            ->and($checkSql('sqlite', true))->not->toContain('FOR UPDATE')
            ->and($checkSql('pgsql', false))->not->toContain('FOR UPDATE')
            ->and($checkSql('pgsql', true))->not->toContain('FOR UPDATE');
    });

    it('does not render the missing row as an HTTP error', function (): void {
        $exception = RepositoryException::rowMissing(MissingRowItem::class, 5);

        expect($exception)->toBeInstanceOf(RepositoryException::class)
            ->not->toBeInstanceOf(HttpExceptionInterface::class);
    });
});
