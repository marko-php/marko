<?php

declare(strict_types=1);

namespace Marko\Database\Repository;

use DateTimeImmutable;
use DateTimeZone;
use Marko\Clock\SystemClock;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\PrimaryReadInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityCollection;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadata;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Entity\EntityState;
use Marko\Database\Entity\PropertyMetadata;
use Marko\Database\Entity\RelationshipLoader;
use Marko\Database\Events\EntityCreated;
use Marko\Database\Events\EntityCreating;
use Marko\Database\Events\EntityDeleted;
use Marko\Database\Events\EntityDeleting;
use Marko\Database\Events\EntityUpdated;
use Marko\Database\Events\EntityUpdating;
use Marko\Database\Exceptions\BatchInsertException;
use Marko\Database\Exceptions\EntityException;
use Marko\Database\Exceptions\EntityNotFoundException;
use Marko\Database\Exceptions\EntityRowMissingException;
use Marko\Database\Exceptions\MissingPrimaryKeyException;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Database\Query\QueryBuilderFactoryInterface;
use Marko\Database\Query\QueryBuilderInterface;
use Marko\Database\Query\QuerySpecification;
use NoDiscard;
use Psr\Clock\ClockInterface;
use ReflectionClass;
use ReflectionProperty;
use Throwable;

/**
 * Abstract base class for entity repositories.
 *
 * Concrete repositories must define the ENTITY_CLASS constant
 * specifying which entity class they manage.
 *
 * @template TEntity of Entity
 * @implements RepositoryInterface<TEntity>
 */
abstract class Repository implements RepositoryInterface
{
    /**
     * The entity class this repository manages.
     * Must be defined in concrete repository classes.
     */
    protected const string ENTITY_CLASS = '';

    /**
     * @var EntityMetadata<TEntity>
     */
    protected readonly EntityMetadata $metadata;

    /**
     * Relationships to eager-load on the next query.
     *
     * @var array<string>
     */
    private array $pendingRelationships = [];

    private readonly RollbackTracker $rollbackTracker;

    /**
     * @param ConnectionInterface $connection Database connection
     * @param EntityMetadataFactory $metadataFactory Factory for entity metadata
     * @param EntityHydrator $hydrator Entity hydrator
     * @param QueryBuilderFactoryInterface|null $queryBuilderFactory Optional factory that creates QueryBuilderInterface instances
     * @param EventDispatcherInterface|null $eventDispatcher Optional event dispatcher for lifecycle events
     * @param RelationshipLoader|null $relationshipLoader Optional loader for eager-loading relationships
     * @param ClockInterface $clock Clock for #[Timestamps]; the container injects the bound clock
     *
     * @throws EntityException|MissingPrimaryKeyException|RepositoryException
     */
    public function __construct(
        protected readonly ConnectionInterface $connection,
        protected readonly EntityMetadataFactory $metadataFactory,
        protected readonly EntityHydrator $hydrator,
        protected readonly ?QueryBuilderFactoryInterface $queryBuilderFactory = null,
        protected readonly ?EventDispatcherInterface $eventDispatcher = null,
        protected readonly ?RelationshipLoader $relationshipLoader = null,
        protected readonly ClockInterface $clock = new SystemClock(),
    ) {
        $this->validateEntityClass();
        $this->rollbackTracker = new RollbackTracker($connection, $hydrator);
        $this->metadata = $this->metadataFactory->parse(static::ENTITY_CLASS);

        if ($this->metadata->isExtender()) {
            throw RepositoryException::extenderCannotHaveRepository(static::ENTITY_CLASS);
        }

        $primaryKeys = array_keys(array_filter(
            $this->metadata->properties,
            fn (PropertyMetadata $property): bool => $property->isPrimaryKey,
        ));

        if (count($primaryKeys) > 1) {
            throw RepositoryException::multiplePrimaryKeys(
                entityClass: static::ENTITY_CLASS,
                properties: $primaryKeys,
            );
        }
    }

    /**
     * Specify relationships to eager-load on the next query.
     *
     * Returns a cloned repository with the pending relationships set.
     *
     * @throws RepositoryException When RelationshipLoader is not configured or relationship name is unknown
     */
    public function with(
        string ...$relationships,
    ): static {
        if ($this->relationshipLoader === null) {
            throw RepositoryException::relationshipLoaderNotConfigured(static::class);
        }

        foreach ($relationships as $name) {
            $topLevel = explode('.', $name, 2)[0];

            if ($this->metadata->getRelationship($topLevel) === null) {
                throw RepositoryException::unknownRelationship(
                    entityClass: static::ENTITY_CLASS,
                    relationshipName: $topLevel,
                    availableRelationships: array_keys($this->metadata->getRelationships()),
                    call: "with('$name') on repository '" . static::class . "'",
                );
            }
        }

        $clone = clone $this;
        $clone->pendingRelationships = array_values($relationships);

        return $clone;
    }

    /**
     * Find an entity by its primary key.
     *
     * @return TEntity|null
     */
    public function find(
        int|string $id,
    ): ?Entity {
        $columnName = $this->metadata->getPrimaryKeyProperty()->columnName;

        $sql = sprintf(
            'SELECT * FROM %s WHERE %s = ?',
            $this->quote($this->metadata->tableName),
            $this->quote($columnName),
        );

        $rows = $this->connection->query($sql, [$id]);

        if (count($rows) === 0) {
            return null;
        }

        $entity = $this->hydrator->hydrate(
            static::ENTITY_CLASS,
            $rows[0],
            $this->metadata,
        );

        $this->eagerLoadRelationships([$entity]);

        return $entity;
    }

    /**
     * Find an entity by its primary key or throw an exception.
     *
     * @return TEntity
     * @throws EntityNotFoundException When entity is not found
     */
    public function findOrFail(
        int|string $id,
    ): Entity {
        $entity = $this->find($id);

        if ($entity === null) {
            throw RepositoryException::entityNotFound(entityClass: static::ENTITY_CLASS, id: $id);
        }

        return $entity;
    }

    /**
     * Find all entities in the repository.
     *
     * @return EntityCollection<TEntity>
     */
    public function findAll(): EntityCollection
    {
        $sql = sprintf('SELECT * FROM %s', $this->quote($this->metadata->tableName));
        $rows = $this->connection->query($sql);

        /** @var list<TEntity> $entities */
        $entities = array_map(
            $this->hydrator->hydrate(
                static::ENTITY_CLASS,
                ?,
                $this->metadata,
            ),
            $rows,
        );

        $this->eagerLoadRelationships($entities);

        return new EntityCollection($entities);
    }

    /**
     * Find entities matching the given criteria.
     *
     * The criteria must not be empty and no value may be null: `= NULL` matches no row. To find rows without a
     * value, use `query()->whereNull()`.
     *
     * @param array<string, mixed> $criteria Pairs to match, keyed by property name or its column name
     * @return EntityCollection<TEntity>
     *
     * @throws EntityException|RepositoryException
     */
    public function findBy(
        array $criteria,
    ): EntityCollection {
        [$where, $bindings] = $this->compileCriteria('findBy', $criteria);

        $sql = sprintf(
            'SELECT * FROM %s WHERE %s',
            $this->quote($this->metadata->tableName),
            $where,
        );

        $rows = $this->connection->query($sql, $bindings);

        /** @var list<TEntity> $entities */
        $entities = array_map(
            $this->hydrator->hydrate(
                static::ENTITY_CLASS,
                ?,
                $this->metadata,
            ),
            $rows,
        );

        $this->eagerLoadRelationships($entities);

        return new EntityCollection($entities);
    }

    /**
     * Find a single entity matching the given criteria.
     *
     * Issues a LIMIT 1 query so the database returns at most one row.
     * The returned entity is fully hydrated and eager-loaded, identical to findBy()->first()
     * but without fetching all matching rows first.
     *
     * The criteria must not be empty and no value may be null: `= NULL` matches no row. To find rows without a
     * value, use `query()->whereNull()`.
     *
     * @param array<string, mixed> $criteria Pairs to match, keyed by property name or its column name
     * @return TEntity|null
     *
     * @throws EntityException|RepositoryException
     */
    public function findOneBy(
        array $criteria,
    ): ?Entity {
        [$where, $bindings] = $this->compileCriteria('findOneBy', $criteria);

        $sql = sprintf(
            'SELECT * FROM %s WHERE %s LIMIT 1',
            $this->quote($this->metadata->tableName),
            $where,
        );

        $rows = $this->connection->query($sql, $bindings);

        if (count($rows) === 0) {
            return null;
        }

        $entity = $this->hydrator->hydrate(
            static::ENTITY_CLASS,
            $rows[0],
            $this->metadata,
        );

        $this->eagerLoadRelationships([$entity]);

        return $entity;
    }

    /**
     * Find a single entity matching the given criteria or throw an exception.
     *
     * @param array<string, mixed> $criteria Pairs to match, as for findOneBy()
     * @return TEntity
     *
     * @throws EntityException|EntityNotFoundException|RepositoryException
     */
    public function findOneByOrFail(
        array $criteria,
    ): Entity {
        $entity = $this->findOneBy($criteria);

        if ($entity === null) {
            throw RepositoryException::entityNotFoundBy(
                entityClass: static::ENTITY_CLASS,
                properties: array_map(strval(?), array_keys($criteria)),
            );
        }

        return $entity;
    }

    /**
     * Save an entity (insert or update).
     *
     * An update throws when the entity's primary key differs from the one it was loaded or saved
     * with, before any event and any statement, and when the row it updates does not exist. Saving
     * a loaded entity without changes runs no query and never throws.
     *
     * @throws EntityException|EntityRowMissingException|RepositoryException
     */
    public function save(
        Entity $entity,
    ): void {
        $this->validateEntityType($entity);
        $this->assertPersistedEntityHasPrimaryKey($entity);
        $this->assertPrimaryKeyUnchanged($entity);

        if ($this->hydrator->isNew($entity, $this->metadata)) {
            $this->eventDispatcher?->dispatch(new EntityCreating($entity, static::ENTITY_CLASS));
            $this->insert($entity);
            $this->eventDispatcher?->dispatch(new EntityCreated($entity, static::ENTITY_CLASS));
        } else {
            $this->eventDispatcher?->dispatch(new EntityUpdating($entity, static::ENTITY_CLASS));
            $this->update($entity);
            $this->eventDispatcher?->dispatch(new EntityUpdated($entity, static::ENTITY_CLASS));
        }
    }

    /**
     * Save an entity's changes only if its row still holds the expected values, and say whether it did.
     *
     * An overridden save() or update() and a plugin on save() do not run for this method.
     *
     * MySQL and MariaDB report changed rows, not matched ones, so an UPDATE that matched a row already
     * holding the new values reports 0. The row is then looked up by key, guard and the bound new values.
     * A value the server stores differently from how it is bound (JSON, FLOAT, a rounded decimal) is not
     * found, and the answer is false: the safe side.
     *
     * @param array<string, mixed> $expected The values the row must hold, keyed by property or column name
     * @return bool True when the row matched and was saved, false when it did not match or is gone
     *
     * @throws EntityException|RepositoryException
     */
    #[NoDiscard]
    public function saveIf(
        Entity $entity,
        array $expected,
    ): bool {
        $this->validateEntityType($entity);
        $this->assertPersistedEntityHasPrimaryKey($entity);
        $this->assertPrimaryKeyUnchanged($entity);

        if ($this->hydrator->isNew($entity, $this->metadata)) {
            throw RepositoryException::notSavedYet(static::ENTITY_CLASS);
        }

        [$guard, $guardBindings] = $this->compileGuard($expected);

        $this->eventDispatcher?->dispatch(new EntityUpdating($entity, static::ENTITY_CLASS));

        $assigned = $this->assignedProperties();
        $before = $this->rollbackTracker->before($entity, $assigned);
        ['data' => $data, 'dirty' => $dirty, 'companions' => $companions] = $this->collectChanges($entity);

        $this->assertGuardedPropertiesCurrent($entity, $expected, $dirty);

        $id = new ReflectionProperty($entity, $this->metadata->primaryKey)->getValue($entity);

        if ($data === []) {
            $matched = $this->rowMatches($id, $guard, $guardBindings);

            if ($matched) {
                $this->eventDispatcher?->dispatch(new EntityUpdated($entity, static::ENTITY_CLASS));
            }

            return $matched;
        }

        $touch = $this->updatedAtWrite($dirty);

        if ($touch !== null) {
            [, $updatedAtColumn, $updatedAtValue] = $touch;
            $data[$updatedAtColumn] = $updatedAtValue;
        }

        $sql = $this->updateSql(array_keys($data), $guard);
        $matched = $this->connection->execute($sql, [...array_values($data), $id, ...$guardBindings]) > 0;

        // MySQL and MariaDB report changed rows: 0 may be a row that already holds the new values.
        if (
            !$matched
            && $this->connection->driverName() === 'mysql'
        ) {
            $matched = $this->rowMatches($id, $guard, $guardBindings, $data);
        }

        if ($matched) {
            if ($touch !== null) {
                new ReflectionProperty($entity, $this->metadata->updatedAtProperty)->setValue($entity, $touch[0]);
            }

            $this->recordSaved($entity, $companions, $before, $assigned);
            $this->eventDispatcher?->dispatch(new EntityUpdated($entity, static::ENTITY_CLASS));
        }

        return $matched;
    }

    /**
     * Whether the row with the key holds the guarded values.
     *
     * It is read from the primary, with a locking read except on SQLite: a replica or the REPEATABLE READ
     * snapshot of a transaction could answer with a state the row no longer has. SQLite has no row locks,
     * and a write already locks the whole database.
     *
     * @param list<mixed> $guardBindings
     * @param array<string, mixed> $values Columns that must hold these values too (null-safe)
     */
    private function rowMatches(
        mixed $id,
        string $guard,
        array $guardBindings,
        array $values = [],
    ): bool {
        $sql = sprintf(
            'SELECT 1 FROM %s WHERE %s = ? AND %s',
            $this->quote($this->metadata->tableName),
            $this->quote($this->metadata->getPrimaryKeyProperty()->columnName),
            $guard,
        );

        foreach (array_keys($values) as $column) {
            $sql .= ' AND ' . $this->quote($column) . ' <=> ?';
        }

        if ($this->connection->driverName() !== 'sqlite') {
            $sql .= ' FOR UPDATE';
        }

        $bindings = [$id, ...$guardBindings, ...array_values($values)];

        $rows = $this->connection instanceof PrimaryReadInterface
            ? $this->connection->onPrimary(fn (): array => $this->connection->query($sql, $bindings))
            : $this->connection->query($sql, $bindings);

        return $rows !== [];
    }

    /**
     * A guarded property that the entity did not change is not written, so the guard alone would answer
     * true while the row keeps another value. An entity that holds such a property is out of date.
     *
     * @param array<string, mixed> $expected
     * @param array<string> $dirty
     * @throws EntityException|RepositoryException
     */
    private function assertGuardedPropertiesCurrent(
        Entity $entity,
        array $expected,
        array $dirty,
    ): void {
        foreach ($expected as $key => $value) {
            $property = $this->guardProperty($key);
            $reflection = new ReflectionProperty($entity, $property->name);

            if (
                in_array($property->name, $dirty, true)
                || $property->name === $this->metadata->updatedAtProperty
                || $property->isPrimaryKey
                || !array_key_exists($property->name, $this->hydrator->getOriginalValues($entity))
                || !$reflection->isInitialized($entity)
            ) {
                continue;
            }

            $current = $this->hydrator->toDatabaseValue($reflection->getValue($entity), $property);

            // An expected value goes through the property's type, as findBy() would match it: '3' for an int 3.
            $expectedValue = $value === null
                ? null
                : $this->hydrator->toDatabaseValue(
                    $this->hydrator->toPhpValue($this->criteriaValue($key, $value), $property),
                    $property,
                );

            if ($current !== $expectedValue) {
                throw RepositoryException::staleGuardedProperty(
                    entityClass: static::ENTITY_CLASS,
                    property: $property->name,
                );
            }
        }
    }

    /**
     * The property an expected value of saveIf() is about, named by the property or its column.
     *
     * @throws RepositoryException
     */
    private function guardProperty(
        string|int $key,
    ): PropertyMetadata {
        return $this->metadata->properties[$key]
            ?? $this->metadata->getPropertyByColumn((string) $key)
            ?? throw RepositoryException::unknownGuardKey(entityClass: static::ENTITY_CLASS, key: (string) $key);
    }

    /**
     * Turn the expected values of saveIf() into a WHERE condition and its bindings.
     *
     * @param array<string, mixed> $expected
     * @return array{string, list<mixed>}
     *
     * @throws EntityException|RepositoryException
     */
    private function compileGuard(
        array $expected,
    ): array {
        if ($expected === []) {
            throw RepositoryException::emptyExpectation(static::class);
        }

        $conditions = [];
        $bindings = [];

        foreach ($expected as $key => $value) {
            $columnName = $this->guardProperty($key)->columnName;
            $column = $this->quote($columnName);

            if ($value === null) {
                $conditions[] = $column . ' IS NULL';

                continue;
            }

            $binding = $this->criteriaValue($key, $value);

            if ($binding === null) {
                throw RepositoryException::nullCriterion(
                    repositoryClass: static::class,
                    method: 'saveIf',
                    property: (string) $key,
                    column: $columnName,
                );
            }

            $conditions[] = $column . ' = ?';
            $bindings[] = $binding;
        }

        return [implode(' AND ', $conditions), $bindings];
    }

    /**
     * An entity that has a snapshot came from a row, or was saved before: without its key it
     * cannot say which row it is, and saving it would insert a copy.
     *
     * @throws RepositoryException
     */
    private function assertPersistedEntityHasPrimaryKey(
        Entity $entity,
    ): void {
        if (!$this->hydrator->hasOriginalValues($entity)) {
            return;
        }

        $property = new ReflectionProperty($entity, $this->metadata->primaryKey);

        if (
            $property->isInitialized($entity)
            && $property->getValue($entity) !== null
        ) {
            return;
        }

        throw RepositoryException::persistedWithoutPrimaryKey(
            entityClass: static::ENTITY_CLASS,
            property: $this->metadata->primaryKey,
        );
    }

    /**
     * An UPDATE or DELETE binds the entity's current key in its WHERE: a changed key would write to
     * another entity's row. For repositories that write by key with their own SQL, which call it
     * before the statement.
     *
     * @throws EntityException|RepositoryException
     */
    protected function assertPrimaryKeyUnchanged(
        Entity $entity,
    ): void {
        if (!$this->hydrator->isPropertyDirty($entity, $this->metadata, $this->metadata->primaryKey)) {
            return;
        }

        throw RepositoryException::primaryKeyChanged(
            entityClass: static::ENTITY_CLASS,
            property: $this->metadata->primaryKey,
        );
    }

    /**
     * Insert multiple entities in a single multi-row INSERT statement.
     *
     * The insert runs through transaction() when the connection supports
     * transactions, so it nests as a savepoint inside a caller's transaction.
     *
     * Generated keys: with RETURNING, keys are matched to entities by the row
     * order the server returns (observed on PostgreSQL and MariaDB 10.5+, not
     * documented by either, covered by integration tests); the row count is
     * checked. On SQLite, which documents RETURNING order as unspecified, the
     * AUTOINCREMENT keys are sorted ascending first, because one statement
     * assigns them in increasing insert order. Without RETURNING (MySQL), keys are LAST_INSERT_ID() + offset *
     * @@auto_increment_increment, which assumes the batch got one consecutive
     * block (not guaranteed under innodb_autoinc_lock_mode 2 while a bulk insert
     * runs on the same table). See RepositoryInterface::insertBatch().
     *
     * @param array<Entity> $entities
     * @throws BatchInsertException|EntityException|RepositoryException|Throwable
     */
    public function insertBatch(
        array $entities,
    ): void {
        $this->assertUniformBatch($entities);

        // Fire Creating events for each entity before insert
        foreach ($entities as $entity) {
            $this->eventDispatcher?->dispatch(new EntityCreating($entity, static::ENTITY_CLASS));
        }

        // The batch opens its own transaction below, so it is captured before one is known to be open.
        $assigned = $this->assignedProperties();
        $before = array_map(
            fn (Entity $entity): ?EntityState => $this->rollbackTracker->before(
                $entity,
                $assigned,
                true,
            ),
            $entities,
        );

        foreach ($entities as $entity) {
            $this->applyInsertTimestamps($entity);
        }

        $allRows = $this->extractBatchRows($entities, true);
        $columns = array_keys($allRows[0]);
        $readsGeneratedKeys = $this->omitsGeneratedKey($allRows[0]);

        if ($readsGeneratedKeys) {
            $this->assertCanReadGeneratedKey();
        }

        // Build multi-row INSERT SQL
        $placeholderRow = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $placeholders = implode(', ', array_fill(0, count($allRows), $placeholderRow));

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES %s',
            $this->quote($this->metadata->tableName),
            implode(', ', array_map($this->quote(...), $columns)),
            $placeholders,
        );

        // Flatten all row values into a single bindings array
        $bindings = [];
        foreach ($allRows as $row) {
            foreach ($row as $value) {
                $bindings[] = $value;
            }
        }

        $write = function () use ($entities, $sql, $bindings, $columns, $readsGeneratedKeys, $before, $assigned): void {
            $pkProperty = $this->metadata->getPrimaryKeyProperty();
            $isAutoIncrement = $pkProperty?->isAutoIncrement === true;

            if (
                $pkProperty !== null
                && (
                    $isAutoIncrement
                    || $readsGeneratedKeys
                )
                && $this->connection->supportsReturning()
            ) {
                // INSERT ... RETURNING <pk> returns exact keys in insert order. On
                // PostgreSQL lastInsertId() resolves to LASTVAL() (the LAST row's id),
                // so the MySQL offset-arithmetic strategy would produce shifted ids,
                // and a generated key has no lastInsertId() at all.
                $pkColumn = $pkProperty->columnName;
                $returningRows = $this->connection->query("$sql RETURNING " . $this->quote($pkColumn), $bindings);

                $actualCount = count($returningRows);
                $expectedCount = count($entities);

                if ($actualCount !== $expectedCount) {
                    throw BatchInsertException::returningRowCountMismatch(
                        expectedCount: $expectedCount,
                        actualCount: $actualCount,
                        pkColumn: $pkColumn,
                    );
                }

                $keys = array_column($returningRows, $pkColumn);

                // SQLite leaves RETURNING row order unspecified. Its generated keys are always AUTOINCREMENT
                // rowids, which one statement assigns in strictly increasing VALUES order, so ascending key
                // order is insert order whatever order the rows come back in.
                if (
                    $isAutoIncrement
                    && $this->connection->driverName() === 'sqlite'
                ) {
                    sort($keys);
                }

                foreach (array_values($entities) as $offset => $entity) {
                    $this->assignPrimaryKey($entity, $pkProperty, $keys[$offset]);
                }
            } else {
                $assignsKeys = $isAutoIncrement
                    && !in_array($pkProperty->columnName, $columns, true);
                $step = $assignsKeys ? $this->readAutoIncrementStep() : 1;

                $this->connection->execute($sql, $bindings);

                // MySQL strategy: LAST_INSERT_ID() returns the FIRST inserted id for a
                // single multi-row INSERT, and each following row advances by
                // auto_increment_increment. InnoDB allocates one consecutive block for a
                // multi-row VALUES insert under every innodb_autoinc_lock_mode, unless
                // (mode 2 only) a bulk insert on the same table interleaves. The step is
                // read before the INSERT because a later statement would reset
                // lastInsertId(). Explicit keys are never overwritten.
                if ($assignsKeys) {
                    $firstId = $this->connection->lastInsertId();
                    $reflection = new ReflectionClass($entities[0]);

                    foreach ($entities as $offset => $entity) {
                        $property = $reflection->getProperty($this->metadata->primaryKey);
                        $property->setValue($entity, $firstId + $offset * $step);
                    }
                }
            }

            // Register original values for dirty tracking
            foreach ($entities as $offset => $entity) {
                $this->hydrator->registerOriginalValues($entity, $this->metadata);
                $this->rollbackTracker->record($entity, $before[$offset], $assigned);
            }
        };

        if ($this->connection instanceof TransactionInterface) {
            $this->connection->transaction($write);
        } else {
            $write();
        }

        // Fire Created events for each entity after insert
        foreach ($entities as $entity) {
            $this->eventDispatcher?->dispatch(new EntityCreated($entity, static::ENTITY_CLASS));
        }
    }

    /**
     * Insert the entities, or update the existing row when one already has
     * the same values in the $uniqueBy properties, in a single statement.
     *
     * $uniqueBy and $update name entity properties, never columns. The
     * conflict properties are always explicit: they must match a unique index
     * (PostgreSQL requires an index on exactly those columns). When $update is
     * null, every property except the $uniqueBy ones, the primary key and the
     * #[Timestamps] created-at property is updated; pass [] to leave existing
     * rows untouched.
     *
     * #[Timestamps] are applied first: created-at is filled when unset and
     * updated-at is set to now. Upsert does not fire lifecycle events, set
     * generated ids or register entities for dirty tracking, because it can't
     * tell which rows were inserted and which were updated. Load the entities
     * again when you need them.
     *
     * @param array<Entity> $entities
     * @param array<int, string> $uniqueBy Properties identifying an existing row
     * @param array<int, string>|null $update Properties to update on conflict
     * @return int Affected-row count as reported by the driver
     * @throws BatchInsertException|EntityException|RepositoryException
     */
    public function upsert(
        array $entities,
        array $uniqueBy,
        ?array $update = null,
    ): int {
        if ($this->queryBuilderFactory === null) {
            throw RepositoryException::queryBuilderNotConfigured(static::class);
        }

        $this->assertUniformBatch($entities);

        $now = $this->now();

        foreach ($entities as $entity) {
            $this->applyInsertTimestamps($entity);
            $this->touchUpdatedAt($entity, $now);
        }

        $rows = $this->extractBatchRows($entities, false);
        $uniqueColumns = $this->propertiesToColumns($uniqueBy, '$uniqueBy');

        if ($update === null) {
            $excluded = $uniqueColumns;
            $excluded[] = $this->metadata->getPrimaryKeyProperty()?->columnName;

            if ($this->metadata->createdAtProperty !== null) {
                $excluded[] = $this->metadata->getPropertyToColumnMap()[$this->metadata->createdAtProperty];
            }

            $updateColumns = array_values(array_filter(
                array_keys($rows[0]),
                fn (string $column): bool => !in_array($column, $excluded, true),
            ));
        } else {
            $updateColumns = $this->propertiesToColumns($update, '$update');
        }

        return $this->queryBuilderFactory->create()
            ->table($this->metadata->tableName)
            ->upsert($rows, $uniqueColumns, $updateColumns);
    }

    /**
     * Map entity property names to their column names.
     *
     * @param array<int, string> $properties
     * @return list<string>
     * @throws RepositoryException
     */
    private function propertiesToColumns(
        array $properties,
        string $argument,
    ): array {
        $map = $this->metadata->getPropertyToColumnMap();

        return array_values(array_map(
            fn (string $property): string => $map[$property]
                ?? throw RepositoryException::unknownProperty(
                    entityClass: $this->metadata->entityClass,
                    property: $property,
                    argument: $argument,
                ),
            $properties,
        ));
    }

    /**
     * Set the #[Timestamps] updated-at property to the given instant.
     */
    private function touchUpdatedAt(
        Entity $entity,
        DateTimeImmutable $now,
    ): void {
        if ($this->metadata->updatedAtProperty === null) {
            return;
        }

        new ReflectionClass($entity)->getProperty($this->metadata->updatedAtProperty)->setValue($entity, $now);
    }

    /**
     * Reject an empty batch, entities with companions, and a batch that mixes
     * entity classes or holds entities this repository does not manage.
     *
     * @param array<Entity> $entities
     * @throws BatchInsertException|RepositoryException
     */
    private function assertUniformBatch(
        array $entities,
    ): void {
        if (count($entities) === 0) {
            throw BatchInsertException::emptyBatch();
        }

        foreach ($entities as $entity) {
            if ($entity->companions() !== []) {
                throw BatchInsertException::companionsNotSupported($entity::class);
            }
        }

        $firstClass = $entities[0]::class;

        foreach ($entities as $index => $entity) {
            if ($entity::class !== $firstClass) {
                throw BatchInsertException::heterogeneousBatch(
                    expectedClass: $firstClass,
                    actualClass: $entity::class,
                    index: $index,
                );
            }
        }

        $this->validateEntityType($entities[0]);
    }

    /**
     * Extract one row per entity and verify every row has the same columns.
     *
     * With $requireKey, an unset key that the database does not fill throws
     * (insertBatch); upsert passes false and leaves such a key to the database.
     *
     * @param array<Entity> $entities
     * @return list<array<string, mixed>>
     * @throws BatchInsertException|EntityException|RepositoryException
     */
    private function extractBatchRows(
        array $entities,
        bool $requireKey,
    ): array {
        $rows = array_values(array_map(
            fn (Entity $entity): array => $this->withoutDatabaseFilledKey(
                $this->hydrator->extract($entity, $this->metadata),
                $requireKey,
            ),
            $entities,
        ));
        $expectedColumns = array_keys($rows[0]);
        $pkProperty = $this->metadata->getPrimaryKeyProperty();
        $firstOmitsGeneratedKey = $this->omitsGeneratedKey($rows[0]);

        foreach ($rows as $index => $row) {
            if (
                $pkProperty !== null
                && $this->omitsGeneratedKey($row) !== $firstOmitsGeneratedKey
            ) {
                throw BatchInsertException::mixedGeneratedKeys(
                    entityClass: $entities[0]::class,
                    property: $pkProperty->name,
                    index: $index,
                );
            }

            if (array_keys($row) !== $expectedColumns) {
                throw BatchInsertException::columnSetMismatch(entityClass: $entities[0]::class, index: $index);
            }
        }

        return $rows;
    }

    /**
     * Leave a primary key the database fills out of an extracted row.
     *
     * An unset or null auto-increment or generated key is removed so the
     * database assigns it. Any other unset or null key throws when $requireKey
     * is true, instead of reaching the database as a NULL key.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     * @throws RepositoryException
     */
    private function withoutDatabaseFilledKey(
        array $row,
        bool $requireKey = true,
    ): array {
        $pkProperty = $this->metadata->getPrimaryKeyProperty();

        if (
            $pkProperty === null
            || ($row[$pkProperty->columnName] ?? null) !== null
        ) {
            return $row;
        }

        if (
            $pkProperty->isAutoIncrement
            || $pkProperty->isGenerated
        ) {
            unset($row[$pkProperty->columnName]);

            return $row;
        }

        if ($requireKey) {
            throw RepositoryException::primaryKeyNotSet(
                entityClass: $this->metadata->entityClass,
                property: $pkProperty->name,
            );
        }

        return $row;
    }

    /**
     * Whether a row leaves out a database-generated key that must be read back.
     *
     * @param array<string, mixed> $row
     */
    private function omitsGeneratedKey(
        array $row,
    ): bool {
        $pkProperty = $this->metadata->getPrimaryKeyProperty();

        return $pkProperty?->isGenerated === true
            && !array_key_exists($pkProperty->columnName, $row);
    }

    /**
     * Read how far MySQL advances the auto-increment key between rows of one INSERT.
     *
     * Other drivers advance by one, so they are not asked.
     *
     * @throws BatchInsertException
     */
    private function readAutoIncrementStep(): int
    {
        if ($this->connection->driverName() !== 'mysql') {
            return 1;
        }

        $rows = $this->connection->query('SELECT @@auto_increment_increment AS auto_increment_increment');
        $value = $rows[0]['auto_increment_increment'] ?? null;

        $isInteger = is_int($value)
            || (
                is_string($value)
                && ctype_digit($value)
            );

        if (
            !$isInteger
            || (int) $value < 1
        ) {
            throw BatchInsertException::unreadableAutoIncrementStep($value);
        }

        return (int) $value;
    }

    /**
     * Fail before inserting when a generated key can't be read back from this connection.
     *
     * @throws RepositoryException
     */
    private function assertCanReadGeneratedKey(): void
    {
        if ($this->connection->supportsReturning()) {
            return;
        }

        throw RepositoryException::generatedKeyNotReadable(
            entityClass: $this->metadata->entityClass,
            property: $this->metadata->primaryKey,
            driverName: $this->connection->driverName(),
        );
    }

    /**
     * Set a key value read back from the database, converted through the key property's cast.
     *
     * @throws EntityException
     */
    private function assignPrimaryKey(
        Entity $entity,
        PropertyMetadata $pkProperty,
        mixed $value,
    ): void {
        new ReflectionClass($entity)
            ->getProperty($pkProperty->name)
            ->setValue($entity, $this->hydrator->toPhpValue($value, $pkProperty));
    }

    /**
     * Delete an entity.
     *
     * Throws when the entity's primary key differs from the one it was loaded or saved with, or
     * when a loaded entity has no key, before any event and any statement. An entity built by hand
     * with its key is deleted. Deleting an entity whose row is already gone does not throw.
     *
     * @throws EntityException|RepositoryException
     */
    public function delete(
        Entity $entity,
    ): void {
        $this->validateEntityType($entity);
        $this->assertPersistedEntityHasPrimaryKey($entity);
        $this->assertPrimaryKeyUnchanged($entity);

        $columnName = $this->metadata->getPrimaryKeyProperty()->columnName;

        $reflection = new ReflectionClass($entity);
        $property = $reflection->getProperty($this->metadata->primaryKey);
        $id = $property->getValue($entity);

        $sql = sprintf(
            'DELETE FROM %s WHERE %s = ?',
            $this->quote($this->metadata->tableName),
            $this->quote($columnName),
        );

        $this->eventDispatcher?->dispatch(new EntityDeleting($entity, static::ENTITY_CLASS));
        $this->connection->execute($sql, [$id]);
        $this->eventDispatcher?->dispatch(new EntityDeleted($entity, static::ENTITY_CLASS));
    }

    /**
     * Create a query builder for custom queries.
     *
     * Returns a RepositoryQueryBuilder that wraps QueryBuilderInterface
     * and provides entity hydration via getEntities() method. Relationships
     * named in with()->query() are kept and loaded by getEntities().
     *
     * @return RepositoryQueryBuilder<TEntity>
     * @throws RepositoryException If no query builder factory was provided
     */
    public function query(): RepositoryQueryBuilder
    {
        return $this->newQueryBuilder();
    }

    /**
     * Return an EntityCollection of entities matching all given specifications.
     *
     * Specifications are applied in order to the RepositoryQueryBuilder wrapper
     * so that specs can call $builder->with() to declare eager loading.
     * Call-site relationships from with()->matching() are pre-seeded and merged
     * with any spec-declared relationships without duplicates.
     *
     * @return EntityCollection<TEntity>
     * @throws RepositoryException If no query builder factory was provided
     */
    public function matching(
        QuerySpecification ...$specifications,
    ): EntityCollection {
        $repositoryQueryBuilder = $this->newQueryBuilder();

        foreach ($specifications as $specification) {
            $specification->apply($repositoryQueryBuilder);
        }

        return $repositoryQueryBuilder->getEntities();
    }

    /**
     * Build the query builder shared by query() and matching(), pre-seeded
     * with the relationships from with().
     *
     * @return RepositoryQueryBuilder<TEntity>
     * @throws RepositoryException If no query builder factory was provided
     */
    private function newQueryBuilder(): RepositoryQueryBuilder
    {
        if ($this->queryBuilderFactory === null) {
            throw RepositoryException::queryBuilderNotConfigured(static::class);
        }

        $queryBuilder = $this->queryBuilderFactory->create();
        $queryBuilder->table($this->metadata->tableName);

        /** @var RepositoryQueryBuilder<TEntity> $repositoryQueryBuilder */
        $repositoryQueryBuilder = new RepositoryQueryBuilder(
            $queryBuilder,
            $this->hydrator,
            $this->metadata,
            static::ENTITY_CLASS,
            $this->relationshipLoader,
            new RelationshipExistsCompiler($this->metadataFactory, $this->queryBuilderFactory),
        );

        if ($this->pendingRelationships !== []) {
            $repositoryQueryBuilder->with(...$this->pendingRelationships);
        }

        return $repositoryQueryBuilder;
    }

    /**
     * Count all entities in the repository.
     *
     * Delegates to the query builder when a factory is configured, otherwise
     * falls back to a raw SQL query. The raw-SQL path exists because Repository
     * can be constructed without a QueryBuilderFactory (e.g. in lightweight
     * contexts that only need find/save), and we must not break that contract.
     */
    public function count(): int
    {
        if ($this->queryBuilderFactory !== null) {
            return $this->query()->count();
        }

        $sql = sprintf(
            'SELECT COUNT(*) as aggregate FROM %s',
            $this->quote($this->metadata->tableName),
        );

        $result = $this->connection->query($sql);

        return (int) ($result[0]['aggregate'] ?? 0);
    }

    /**
     * Check if an entity with the given ID exists.
     *
     * Issues a `SELECT 1 FROM <table> WHERE <pk> = ? LIMIT 1` probe —
     * no hydration, no eager-loading.
     */
    public function exists(
        int|string $id,
    ): bool {
        $columnName = $this->metadata->getPrimaryKeyProperty()->columnName;

        $sql = sprintf(
            'SELECT 1 FROM %s WHERE %s = ? LIMIT 1',
            $this->quote($this->metadata->tableName),
            $this->quote($columnName),
        );

        $rows = $this->connection->query($sql, [$id]);

        return count($rows) > 0;
    }

    /**
     * Check if any entity matches the given criteria.
     *
     * Issues a `SELECT 1 FROM <table> WHERE ... LIMIT 1` probe —
     * no hydration, no eager-loading.
     *
     * The criteria must not be empty and no value may be null: `= NULL` matches no row. To find rows without a
     * value, use `query()->whereNull()`.
     *
     * @param array<string, mixed> $criteria Pairs to match, keyed by property name or its column name
     *
     * @throws EntityException|RepositoryException
     */
    public function existsBy(
        array $criteria,
    ): bool {
        [$where, $bindings] = $this->compileCriteria('existsBy', $criteria);

        $sql = sprintf(
            'SELECT 1 FROM %s WHERE %s LIMIT 1',
            $this->quote($this->metadata->tableName),
            $where,
        );

        $rows = $this->connection->query($sql, $bindings);

        return count($rows) > 0;
    }

    /**
     * Quote a table or column name through the connection, so reserved words (`key`, `group`, `order`), mixed
     * case and embedded delimiters are safe on every driver.
     */
    private function quote(
        string $identifier,
    ): string {
        return $this->connection->quoteIdentifier($identifier);
    }

    /**
     * Turn criteria into a WHERE condition and its bindings.
     *
     * @param array<string|int, mixed> $criteria
     * @return array{string, list<mixed>}
     *
     * @throws EntityException|RepositoryException
     */
    private function compileCriteria(
        string $method,
        array $criteria,
    ): array {
        if ($criteria === []) {
            throw RepositoryException::emptyCriteria(repositoryClass: static::class, method: $method);
        }

        $propertyToColumn = $this->metadata->getPropertyToColumnMap();
        $conditions = [];
        $bindings = [];

        foreach ($criteria as $property => $value) {
            $column = $propertyToColumn[$property] ?? $property;
            $binding = $this->criteriaValue($property, $value);

            if ($binding === null) {
                throw RepositoryException::nullCriterion(
                    repositoryClass: static::class,
                    method: $method,
                    property: (string) $property,
                    column: (string) $column,
                );
            }

            $conditions[] = $this->quote($column) . ' = ?';
            $bindings[] = $binding;
        }

        return [implode(' AND ', $conditions), $bindings];
    }

    /**
     * Convert a criteria value through the cast pipeline when the key is a mapped property or its column.
     *
     * @throws EntityException
     */
    private function criteriaValue(
        string|int $property,
        mixed $value,
    ): mixed {
        $propertyMetadata = $this->metadata->properties[$property]
            ?? $this->metadata->getPropertyByColumn((string) $property);

        return $propertyMetadata !== null
            ? $this->hydrator->criteriaValue($value, $propertyMetadata, $this->metadata)
            : $value;
    }

    /**
     * Check if a column value is unique, optionally excluding an entity by ID.
     *
     * Issues a `SELECT 1 FROM <table> WHERE <column> = ? [AND <pk> != ?] LIMIT 1`
     * probe — no hydration, no eager-loading.
     */
    protected function isColumnUnique(
        string $column,
        mixed $value,
        int|string|null $excludeId = null,
    ): bool {
        $sql = sprintf(
            'SELECT 1 FROM %s WHERE %s = ?',
            $this->quote($this->metadata->tableName),
            $this->quote($column),
        );
        $bindings = [$value];

        if ($excludeId !== null) {
            $pkColumn = $this->metadata->getPrimaryKeyProperty()->columnName;
            $sql .= ' AND ' . $this->quote($pkColumn) . ' != ?';
            $bindings[] = $excludeId;
        }

        $sql .= ' LIMIT 1';

        $rows = $this->connection->query($sql, $bindings);

        return count($rows) === 0;
    }

    /**
     * The current instant used for #[Timestamps]: the injected clock's time, in UTC.
     */
    protected function now(): DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * Fill unset #[Timestamps] properties with a single shared instant.
     */
    private function applyInsertTimestamps(
        Entity $entity,
    ): void {
        $now = null;
        $reflection = new ReflectionClass($entity);

        foreach ([$this->metadata->createdAtProperty, $this->metadata->updatedAtProperty] as $name) {
            if ($name === null) {
                continue;
            }

            $property = $reflection->getProperty($name);

            if (
                !$property->isInitialized($entity)
                || $property->getValue($entity) === null
            ) {
                $property->setValue($entity, $now ??= $this->now());
            }
        }
    }

    /**
     * Insert a new entity.
     *
     * An unset or null auto-increment or generated key is left to the database.
     * A generated key is read back with INSERT ... RETURNING; on a connection
     * without RETURNING, and for any other unset key, this throws.
     *
     * @throws EntityException|RepositoryException
     */
    protected function insert(
        Entity $entity,
    ): void {
        $assigned = $this->assignedProperties();
        $before = $this->rollbackTracker->before($entity, $assigned);

        $this->applyInsertTimestamps($entity);

        $data = $this->withoutDatabaseFilledKey($this->hydrator->extractAll($entity, $this->metadata));

        $pkProperty = $this->metadata->getPrimaryKeyProperty();
        $readsGeneratedKey = $this->omitsGeneratedKey($data);

        if ($readsGeneratedKey) {
            $this->assertCanReadGeneratedKey();
        }

        $columns = array_keys($data);
        $placeholders = array_fill(0, count($columns), '?');

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->quote($this->metadata->tableName),
            implode(', ', array_map($this->quote(...), $columns)),
            implode(', ', $placeholders),
        );

        if (
            $readsGeneratedKey
            && $pkProperty !== null
        ) {
            // The database generated the key: read it back in the same statement.
            $pkColumn = $pkProperty->columnName;
            $rows = $this->connection->query("$sql RETURNING " . $this->quote($pkColumn), array_values($data));

            if (count($rows) !== 1) {
                throw RepositoryException::returningRowCountMismatch(
                    entityClass: $this->metadata->entityClass,
                    column: $pkColumn,
                    expectedCount: 1,
                    actualCount: count($rows),
                );
            }

            $this->assignPrimaryKey($entity, $pkProperty, $rows[0][$pkColumn]);
        } else {
            $this->connection->execute($sql, array_values($data));
        }

        // Set the generated ID on the entity
        if ($pkProperty?->isAutoIncrement === true) {
            $reflection = new ReflectionClass($entity);
            $property = $reflection->getProperty($this->metadata->primaryKey);
            $property->setValue($entity, $this->connection->lastInsertId());
        }

        $this->hydrator->registerOriginalValues($entity, $this->metadata);

        // Register original values for each freshly-attached companion so that
        // subsequent update() calls can dirty-track them correctly.
        $this->registerCompanionSnapshots(array_map(
            fn (Entity $companion): array => [$companion, $this->metadataFactory->parse($companion::class)],
            $entity->companions(),
        ));

        $this->rollbackTracker->record($entity, $before, $assigned);
    }

    /**
     * The properties a save assigns on its own: the key and the #[Timestamps] ones.
     *
     * @return list<string>
     */
    private function assignedProperties(): array
    {
        return array_values(array_filter([
            $this->metadata->primaryKey,
            $this->metadata->createdAtProperty,
            $this->metadata->updatedAtProperty,
        ]));
    }

    /**
     * Take the dirty-checking snapshot of each companion, and log its previous state so a rollback
     * puts it back.
     *
     * @param array<array{Entity, EntityMetadata<Entity>}> $companions
     * @throws EntityException
     */
    private function registerCompanionSnapshots(
        array $companions,
    ): void {
        $states = [];

        foreach ($companions as [$companion, $companionMetadata]) {
            $states[] = [$companion, $this->rollbackTracker->before($companion, [])];
            $this->hydrator->registerOriginalValues($companion, $companionMetadata);
        }

        foreach ($states as [$companion, $before]) {
            $this->rollbackTracker->record($companion, $before, []);
        }
    }

    /**
     * Update an existing entity.
     *
     * Only dirty (changed) fields are updated to minimize database operations.
     * Dirty fields from attached companions are merged into the same UPDATE statement.
     * A companion attached after loading has no snapshot: all its initialised properties are written.
     *
     * Throws when an EntityUpdating observer changed the primary key, and when no row has the key:
     * an UPDATE that reports no affected row is followed by a lookup on the primary. An entity
     * without a snapshot and nothing to write gets the same lookup.
     *
     * @throws EntityException|EntityRowMissingException|RepositoryException
     */
    protected function update(
        Entity $entity,
    ): void {
        $assigned = $this->assignedProperties();
        $before = $this->rollbackTracker->before($entity, $assigned);

        $reflection = new ReflectionClass($entity);

        ['data' => $data, 'dirty' => $dirtyProperties, 'companions' => $participatingCompanions]
            = $this->collectChanges($entity);

        // Get the primary key value for the WHERE clause
        $id = $reflection->getProperty($this->metadata->primaryKey)->getValue($entity);

        // If no fields are dirty (parent + companions), skip the update. An entity without a
        // snapshot was never loaded or saved: its key was set by hand, so the row may not exist.
        if ($data === []) {
            if (!$this->hydrator->hasOriginalValues($entity)) {
                $this->assertRowExists($id);
            }

            return;
        }

        $touch = $this->updatedAtWrite($dirtyProperties);

        if ($touch !== null) {
            [$now, $updatedAtColumn, $updatedAtValue] = $touch;
            $reflection->getProperty($this->metadata->updatedAtProperty)->setValue($entity, $now);
            $data[$updatedAtColumn] = $updatedAtValue;
        }

        $bindings = array_values($data);
        $bindings[] = $id;

        if ($this->connection->execute($this->updateSql(array_keys($data)), $bindings) === 0) {
            $this->assertRowExists($id);
        }

        $this->recordSaved($entity, $participatingCompanions, $before, $assigned);
    }

    /**
     * The UPDATE of the columns, by the primary key and, when given, a guard condition.
     *
     * @param array<string> $columns
     */
    private function updateSql(
        array $columns,
        ?string $guard = null,
    ): string {
        $sql = sprintf(
            'UPDATE %s SET %s WHERE %s = ?',
            $this->quote($this->metadata->tableName),
            implode(', ', array_map(fn (string $column): string => $this->quote($column) . ' = ?', $columns)),
            $this->quote($this->metadata->getPrimaryKeyProperty()->columnName),
        );

        return $guard === null
            ? $sql
            : "$sql AND $guard";
    }

    /**
     * The instant an update writes to the #[Timestamps] updated-at column, with that column and the value
     * to bind. Null when the entity has no updated-at property or the caller changed it.
     *
     * @param array<string> $dirty
     * @return array{DateTimeImmutable, string, mixed}|null
     * @throws EntityException
     */
    private function updatedAtWrite(
        array $dirty,
    ): ?array {
        $updatedAt = $this->metadata->updatedAtProperty;

        if (
            $updatedAt === null
            || in_array($updatedAt, $dirty, true)
        ) {
            return null;
        }

        $now = $this->now();
        $updatedAtMetadata = $this->metadata->properties[$updatedAt];

        return [$now, $updatedAtMetadata->columnName, $this->hydrator->toDatabaseValue($now, $updatedAtMetadata)];
    }

    /**
     * Collect what an update writes: the dirty columns of the entity and its companions, with their
     * database values.
     *
     * A companion with a snapshot, even an empty one, writes its dirty properties. One without a
     * snapshot was attached after loading, or to a new entity: it writes every initialised property.
     *
     * @return array{data: array<string, mixed>, dirty: array<string>, companions: array<array{Entity, EntityMetadata<Entity>}>}
     * @throws EntityException|RepositoryException
     */
    private function collectChanges(
        Entity $entity,
    ): array {
        $propertyToColumn = $this->metadata->getPropertyToColumnMap();

        // Get the dirty properties for the parent
        $dirtyProperties = $this->hydrator->getDirtyProperties($entity, $this->metadata);

        // An EntityUpdating observer may have changed the key after save() checked it.
        if (in_array($this->metadata->primaryKey, $dirtyProperties, true)) {
            throw RepositoryException::primaryKeyChanged(
                entityClass: static::ENTITY_CLASS,
                property: $this->metadata->primaryKey,
            );
        }

        // Extract only the dirty field values for the parent
        $reflection = new ReflectionClass($entity);
        $data = [];

        foreach ($dirtyProperties as $propertyName) {
            $property = $reflection->getProperty($propertyName);
            $value = $property->getValue($entity);
            $columnName = $propertyToColumn[$propertyName];

            $data[$columnName] = $this->hydrator->toDatabaseValue($value, $this->metadata->properties[$propertyName]);
        }

        // Collect the companion data.
        $participatingCompanions = [];

        foreach ($entity->companions() as $companion) {
            $companionMetadata = $this->metadataFactory->parse($companion::class);
            $companionReflection = new ReflectionClass($companion);
            $companionPropertyToColumn = $companionMetadata->getPropertyToColumnMap();

            $companionProperties = $this->hydrator->hasOriginalValues($companion)
                ? $this->hydrator->getDirtyProperties($companion, $companionMetadata)
                : array_keys(array_filter(
                    $companionMetadata->properties,
                    fn (PropertyMetadata $meta): bool => $companionReflection
                        ->getProperty($meta->name)
                        ->isInitialized($companion),
                ));

            foreach ($companionProperties as $propertyName) {
                $property = $companionReflection->getProperty($propertyName);
                $value = $property->getValue($companion);
                $columnName = $companionPropertyToColumn[$propertyName];

                $data[$columnName] = $this->hydrator->toDatabaseValue(
                    $value,
                    $companionMetadata->properties[$propertyName],
                );
            }

            $participatingCompanions[] = [$companion, $companionMetadata];
        }

        return ['data' => $data, 'dirty' => $dirtyProperties, 'companions' => $participatingCompanions];
    }

    /**
     * Refresh the snapshots of a saved entity and its participating companions, and record the save
     * for a transaction rollback.
     *
     * @param array<array{Entity, EntityMetadata<Entity>}> $companions
     * @param list<string> $assigned
     * @throws EntityException
     */
    private function recordSaved(
        Entity $entity,
        array $companions,
        ?EntityState $before,
        array $assigned,
    ): void {
        $this->hydrator->registerOriginalValues($entity, $this->metadata);

        // Refresh original values snapshots for participating companions
        $this->registerCompanionSnapshots($companions);

        $this->rollbackTracker->record($entity, $before, $assigned);
    }

    /**
     * An UPDATE that changes no row also reports 0 when the values were already stored (MySQL), so the
     * row is looked up. It is read from the primary: a replica may not have the row yet.
     *
     * @throws EntityException|EntityRowMissingException
     */
    private function assertRowExists(
        mixed $id,
    ): void {
        $sql = sprintf(
            'SELECT 1 FROM %s WHERE %s = ?',
            $this->quote($this->metadata->tableName),
            $this->quote($this->metadata->getPrimaryKeyProperty()->columnName),
        );

        // On MySQL and MariaDB a plain SELECT reads the transaction's REPEATABLE READ snapshot, while the
        // UPDATE read current data: a row deleted since would still be found. A locking read sees current data.
        if ($this->connection->driverName() === 'mysql') {
            $sql .= ' FOR UPDATE';
        }

        $rows = $this->connection instanceof PrimaryReadInterface
            ? $this->connection->onPrimary(fn (): array => $this->connection->query($sql, [$id]))
            : $this->connection->query($sql, [$id]);

        if ($rows !== []) {
            return;
        }

        throw RepositoryException::rowMissing(entityClass: static::ENTITY_CLASS, id: $this->describeKey($id));
    }

    /**
     * A key with a cast is reported by its database value, or by its type when that is no int or string.
     *
     * @throws EntityException
     */
    private function describeKey(
        mixed $id,
    ): int|string {
        if (
            is_int($id)
            || is_string($id)
        ) {
            return $id;
        }

        $databaseValue = $this->hydrator->toDatabaseValue($id, $this->metadata->getPrimaryKeyProperty());

        return (is_int($databaseValue) || is_string($databaseValue))
            ? $databaseValue
            : get_debug_type($id);
    }

    /**
     * Eager-load any pending relationships on the given entities.
     *
     * Supports dot-notation for nested eager loading (e.g. 'comments.author').
     *
     * @param Entity[] $entities
     */
    private function eagerLoadRelationships(
        array $entities,
    ): void {
        if (
            $this->pendingRelationships === []
            || $this->relationshipLoader === null
            || $entities === []
        ) {
            return;
        }

        $tree = RelationshipLoader::parseRelationshipTree($this->pendingRelationships);
        $this->relationshipLoader->loadNested($entities, $tree, $this->metadata);
    }

    /**
     * Validate that ENTITY_CLASS constant is defined.
     */
    private function validateEntityClass(): void
    {
        if (static::ENTITY_CLASS === '') {
            throw RepositoryException::missingEntityClass(static::class);
        }
    }

    /**
     * Validate that the entity is of the correct type.
     */
    private function validateEntityType(
        Entity $entity,
    ): void {
        $expectedClass = static::ENTITY_CLASS;
        if (!$entity instanceof $expectedClass) {
            throw RepositoryException::invalidEntityType(
                repositoryClass: static::class,
                expectedClass: static::ENTITY_CLASS,
                actualClass: $entity::class,
            );
        }
    }
}
