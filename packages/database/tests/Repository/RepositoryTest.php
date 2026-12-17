<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Repository;

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\StatementInterface;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityCollection;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadata;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Exceptions\BatchInsertException;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Database\Query\QueryBuilderFactoryInterface;
use Marko\Database\Query\QueryBuilderInterface;
use Marko\Database\Repository\Repository;
use Marko\Database\Repository\RepositoryInterface;
use ReflectionClass;
use RuntimeException;
use SortDirection;

#[Table('users')]
class RepositoryTestUser extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $name;

    #[Column('email_address')]
    public string $email;

    #[Column]
    public bool $isActive;
}

/**
 * A concrete repository implementation for testing.
 */
class UserRepository extends Repository
{
    protected const string ENTITY_CLASS = RepositoryTestUser::class;
}

/**
 * A repository without ENTITY_CLASS constant for testing error handling.
 */
class InvalidRepository extends Repository {}

// --- Companion / extender fixtures ---

/** Parent entity that can be extended by RepositoryTestUserProfile. */
#[Table('accounts')]
class RepositoryTestAccount extends Entity
{
    /** @noinspection PhpUnused - Entity property for structural definition */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property for structural definition */
    #[Column]
    public string $username;
}

/** Extender entity — extends RepositoryTestAccount. */
#[Table(extends: RepositoryTestAccount::class)]
class RepositoryTestAccountProfile extends Entity
{
    /** @noinspection PhpUnused - Entity property for structural definition */
    #[Column]
    public string $bio;

    /** @noinspection PhpUnused - Entity property for structural definition */
    #[Column]
    public string $website;
}

/** Second extender entity — extends RepositoryTestAccount. */
#[Table(extends: RepositoryTestAccount::class)]
class RepositoryTestAccountSettings extends Entity
{
    /** @noinspection PhpUnused - Entity property for structural definition */
    #[Column]
    public bool $notifications;
}

/** Repository for RepositoryTestAccount. */
class AccountRepository extends Repository
{
    protected const string ENTITY_CLASS = RepositoryTestAccount::class;
}

/** Repository whose ENTITY_CLASS is an extender — should throw on construction. */
class ExtenderRepository extends Repository
{
    protected const string ENTITY_CLASS = RepositoryTestAccountProfile::class;
}

// Test RepositoryInterface method definitions

it('defines RepositoryInterface with find(id) method', function (): void {
    $reflection = new ReflectionClass(RepositoryInterface::class);

    expect($reflection->hasMethod('find'))->toBeTrue();

    $method = $reflection->getMethod('find');
    expect($method->isPublic())->toBeTrue();

    $parameters = $method->getParameters();
    $returnType = $method->getReturnType();
    $idType = (string) $parameters[0]->getType();
    expect($parameters)->toHaveCount(1)
        ->and($parameters[0]->getName())->toBe('id')
        ->and(str_contains($idType, 'int'))->toBeTrue()
        ->and(str_contains($idType, 'string'))->toBeTrue()
        ->and($returnType->allowsNull())->toBeTrue()
        ->and($returnType->getName())->toBe(Entity::class);
});

it('defines RepositoryInterface with findAll() method', function (): void {
    $reflection = new ReflectionClass(RepositoryInterface::class);

    expect($reflection->hasMethod('findAll'))->toBeTrue();

    $method = $reflection->getMethod('findAll');
    $returnType = $method->getReturnType();
    expect($method->isPublic())->toBeTrue()
        ->and($method->getParameters())->toBeEmpty()
        ->and($returnType->getName())->toBe(EntityCollection::class);
});

it('defines RepositoryInterface with findBy(criteria) method', function (): void {
    $reflection = new ReflectionClass(RepositoryInterface::class);

    expect($reflection->hasMethod('findBy'))->toBeTrue();

    $method = $reflection->getMethod('findBy');
    $parameters = $method->getParameters();
    $returnType = $method->getReturnType();
    expect($method->isPublic())->toBeTrue()
        ->and($parameters)->toHaveCount(1)
        ->and($parameters[0]->getName())->toBe('criteria')
        ->and($parameters[0]->getType()->getName())->toBe('array')
        ->and($returnType->getName())->toBe(EntityCollection::class);
});

it('defines RepositoryInterface with findOneBy(criteria) method', function (): void {
    $reflection = new ReflectionClass(RepositoryInterface::class);

    expect($reflection->hasMethod('findOneBy'))->toBeTrue();

    $method = $reflection->getMethod('findOneBy');
    $parameters = $method->getParameters();
    $returnType = $method->getReturnType();
    expect($method->isPublic())->toBeTrue()
        ->and($parameters)->toHaveCount(1)
        ->and($parameters[0]->getName())->toBe('criteria')
        ->and($parameters[0]->getType()->getName())->toBe('array')
        ->and($returnType->allowsNull())->toBeTrue()
        ->and($returnType->getName())->toBe(Entity::class);
});

it('defines RepositoryInterface with save(entity) method', function (): void {
    $reflection = new ReflectionClass(RepositoryInterface::class);

    expect($reflection->hasMethod('save'))->toBeTrue();

    $method = $reflection->getMethod('save');
    $parameters = $method->getParameters();
    $returnType = $method->getReturnType();
    expect($method->isPublic())->toBeTrue()
        ->and($parameters)->toHaveCount(1)
        ->and($parameters[0]->getName())->toBe('entity')
        ->and($parameters[0]->getType()->getName())->toBe(Entity::class)
        ->and($returnType->getName())->toBe('void');
});

it('defines RepositoryInterface with delete(entity) method', function (): void {
    $reflection = new ReflectionClass(RepositoryInterface::class);

    expect($reflection->hasMethod('delete'))->toBeTrue();

    $method = $reflection->getMethod('delete');
    $parameters = $method->getParameters();
    $returnType = $method->getReturnType();
    expect($method->isPublic())->toBeTrue()
        ->and($parameters)->toHaveCount(1)
        ->and($parameters[0]->getName())->toBe('entity')
        ->and($parameters[0]->getType()->getName())->toBe(Entity::class)
        ->and($returnType->getName())->toBe('void');
});

it('creates Repository base class implementing interface', function (): void {
    $reflection = new ReflectionClass(Repository::class);

    expect($reflection->implementsInterface(RepositoryInterface::class))->toBeTrue()
        ->and($reflection->isAbstract())->toBeTrue();
});

it('requires ENTITY_CLASS constant in concrete repositories', function (): void {
    $reflection = new ReflectionClass(UserRepository::class);

    expect($reflection->hasConstant('ENTITY_CLASS'))->toBeTrue()
        ->and($reflection->getConstant('ENTITY_CLASS'))->toBe(RepositoryTestUser::class);
});

it('throws RepositoryException if ENTITY_CLASS not defined', function (): void {
    $connection = createMockConnection();
    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    new InvalidRepository($connection, $metadataFactory, $hydrator);
})->throws(RepositoryException::class, 'does not define ENTITY_CLASS constant');

it('uses EntityMetadata to determine table and columns', function (): void {
    $connection = createMockConnection();
    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);

    // Access the metadata via reflection to verify it was set
    $reflection = new ReflectionClass($repository);
    $metadataProperty = $reflection->getProperty('metadata');
    $metadata = $metadataProperty->getValue($repository);

    expect($metadata)->toBeInstanceOf(EntityMetadata::class)
        ->and($metadata->tableName)->toBe('users')
        ->and($metadata->entityClass)->toBe(RepositoryTestUser::class);
});

it('uses EntityHydrator to convert rows to entities', function (): void {
    // Column names must match what EntityMetadataFactory generates:
    // - 'id' maps to 'id' column
    // - 'name' maps to 'name' column
    // - 'email' maps to 'email_address' column (explicit in #[Column('email_address')])
    // - 'isActive' maps to 'is_active' column (no explicit name, uses snake_case of property name)
    $connection = createMockConnection([
        [
            'id' => 1,
            'name' => 'John Doe',
            'email_address' => 'john@example.com',
            'is_active' => 1,
        ],
    ]);
    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);

    $user = $repository->find(1);

    expect($user)->toBeInstanceOf(RepositoryTestUser::class)
        ->and($user->id)->toBe(1)
        ->and($user->name)->toBe('John Doe')
        ->and($user->email)->toBe('john@example.com')
        ->and($user->isActive)->toBeTrue();
});

it('injects ConnectionInterface via constructor', function (): void {
    $connection = createMockConnection();
    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);

    $reflection = new ReflectionClass($repository);
    $connectionProperty = $reflection->getProperty('connection');
    $connectionValue = $connectionProperty->getValue($repository);

    expect($connectionValue)->toBeInstanceOf(ConnectionInterface::class);
});

// Test find functionality

it('finds entity by primary key with find(id)', function (): void {
    $connection = createMockConnection([
        [
            'id' => 42,
            'name' => 'Jane Doe',
            'email_address' => 'jane@example.com',
            'is_active' => 1,
        ],
    ]);
    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);
    $user = $repository->find(42);

    expect($user)->toBeInstanceOf(RepositoryTestUser::class)
        ->and($user->id)->toBe(42)
        ->and($user->name)->toBe('Jane Doe')
        ->and($user->email)->toBe('jane@example.com');
});

it('returns null when entity not found', function (): void {
    $connection = createMockConnection();
    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);
    $user = $repository->find(999);

    expect($user)->toBeNull();
});

it('defines RepositoryInterface with findOrFail(id) method', function (): void {
    $reflection = new ReflectionClass(RepositoryInterface::class);

    expect($reflection->hasMethod('findOrFail'))->toBeTrue();

    $method = $reflection->getMethod('findOrFail');
    expect($method->isPublic())->toBeTrue();

    $parameters = $method->getParameters();
    $returnType = $method->getReturnType();
    $idType = (string) $parameters[0]->getType();
    expect($parameters)->toHaveCount(1)
        ->and($parameters[0]->getName())->toBe('id')
        ->and(str_contains($idType, 'int'))->toBeTrue()
        ->and(str_contains($idType, 'string'))->toBeTrue()
        ->and($returnType->allowsNull())->toBeFalse()
        ->and($returnType->getName())->toBe(Entity::class);
});

it('finds entity by primary key with findOrFail(id)', function (): void {
    $connection = createMockConnection([
        [
            'id' => 42,
            'name' => 'Jane Doe',
            'email_address' => 'jane@example.com',
            'is_active' => 1,
        ],
    ]);
    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);
    $user = $repository->findOrFail(42);

    expect($user)->toBeInstanceOf(RepositoryTestUser::class)
        ->and($user->id)->toBe(42)
        ->and($user->name)->toBe('Jane Doe');
});

it('throws RepositoryException when findOrFail() entity not found', function (): void {
    $connection = createMockConnection();
    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);
    $repository->findOrFail(999);
})->throws(
    RepositoryException::class,
    "Entity 'Marko\\Database\\Tests\\Repository\\RepositoryTestUser' with ID 999 not found",
);

it('finds all entities with findAll()', function (): void {
    $connection = createMockConnection([
        ['id' => 1, 'name' => 'Alice', 'email_address' => 'alice@example.com', 'is_active' => 1],
        ['id' => 2, 'name' => 'Bob', 'email_address' => 'bob@example.com', 'is_active' => 0],
    ]);
    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);
    $users = $repository->findAll();

    expect($users)->toBeInstanceOf(EntityCollection::class)
        ->and($users->count())->toBe(2)
        ->and($users->first())->toBeInstanceOf(RepositoryTestUser::class)
        ->and($users->first()->name)->toBe('Alice')
        ->and($users->last()->name)->toBe('Bob');
});

it('finds entities by criteria array with findBy(array)', function (): void {
    $connection = createMockConnection([
        ['id' => 1, 'name' => 'Alice', 'email_address' => 'alice@example.com', 'is_active' => 1],
        ['id' => 3, 'name' => 'Charlie', 'email_address' => 'charlie@example.com', 'is_active' => 1],
    ]);
    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);
    $users = $repository->findBy(['isActive' => true]);

    expect($users)->toBeInstanceOf(EntityCollection::class)
        ->and($users->count())->toBe(2)
        ->and($users->first()->isActive)->toBeTrue()
        ->and($users->last()->isActive)->toBeTrue();
});

it('finds single entity by criteria with findOneBy(array)', function (): void {
    $connection = createMockConnection([
        ['id' => 2, 'name' => 'Bob', 'email_address' => 'bob@example.com', 'is_active' => 1],
    ]);
    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);
    $user = $repository->findOneBy(['name' => 'Bob']);

    expect($user)->toBeInstanceOf(RepositoryTestUser::class)
        ->and($user->name)->toBe('Bob');
});

it('inserts new entity with save() when no ID', function (): void {
    $executedSql = [];
    $executedBindings = [];

    $connection = new class ($executedSql, $executedBindings) implements ConnectionInterface
    {
        public function __construct(
            private array &$executedSql,
            private array &$executedBindings,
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
            return [];
        }

        public function execute(
            string $sql,
            array $bindings = [],
        ): int {
            $this->executedSql[] = $sql;
            $this->executedBindings[] = $bindings;

            return 1;
        }

        public function prepare(
            string $sql,
        ): StatementInterface {
            throw new RuntimeException('Not implemented');
        }

        public function lastInsertId(): int
        {
            return 123;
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
    };

    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);

    $user = new RepositoryTestUser();
    $user->name = 'New User';
    $user->email = 'new@example.com';
    $user->isActive = true;

    $repository->save($user);

    expect($executedSql)->toHaveCount(1)
        ->and($executedSql[0])->toContain('INSERT INTO')
        ->and($executedSql[0])->toContain('users');
});

it('updates existing entity with save() when has ID', function (): void {
    $executedSql = [];
    $executedBindings = [];

    $connection = new class ($executedSql, $executedBindings) implements ConnectionInterface
    {
        private bool $firstQuery = true;

        public function __construct(
            private array &$executedSql,
            private array &$executedBindings,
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
            // First query returns the existing entity
            if ($this->firstQuery) {
                $this->firstQuery = false;

                return [
                    ['id' => 1, 'name' => 'Original', 'email_address' => 'orig@example.com', 'is_active' => 1],
                ];
            }

            return [];
        }

        public function execute(
            string $sql,
            array $bindings = [],
        ): int {
            $this->executedSql[] = $sql;
            $this->executedBindings[] = $bindings;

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
    };

    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);

    // Fetch an existing entity so hydrator tracks it
    $user = $repository->find(1);
    $user->name = 'Updated';

    $repository->save($user);

    expect($executedSql)->toHaveCount(1)
        ->and($executedSql[0])->toContain('UPDATE')
        ->and($executedSql[0])->toContain('users');
});

it('only updates dirty fields on existing entity', function (): void {
    $executedSql = [];
    $executedBindings = [];

    $connection = new class ($executedSql, $executedBindings) implements ConnectionInterface
    {
        private bool $firstQuery = true;

        public function __construct(
            private array &$executedSql,
            private array &$executedBindings,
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
            if ($this->firstQuery) {
                $this->firstQuery = false;

                return [
                    ['id' => 1, 'name' => 'Original', 'email_address' => 'orig@example.com', 'is_active' => 1],
                ];
            }

            return [];
        }

        public function execute(
            string $sql,
            array $bindings = [],
        ): int {
            $this->executedSql[] = $sql;
            $this->executedBindings[] = $bindings;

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
    };

    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);

    // Fetch entity - hydrator will track original values
    $user = $repository->find(1);

    // Only change name, not email or isActive
    $user->name = 'Changed Name';

    $repository->save($user);

    expect($executedSql)->toHaveCount(1);

    // The SQL should only update the dirty field (name)
    $sql = $executedSql[0];
    // Should not contain email_address in SET clause (only in bindings/conditions)
    $setClause = substr($sql, strpos($sql, 'SET'), strpos($sql, 'WHERE') - strpos($sql, 'SET'));
    expect($sql)->toContain('name')
        ->and($setClause)->not->toContain('email_address')
        ->and($setClause)->not->toContain('is_active');
});

it('sets auto-generated ID on entity after insert', function (): void {
    $connection = new class () implements ConnectionInterface
    {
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
            return 1;
        }

        public function prepare(
            string $sql,
        ): StatementInterface {
            throw new RuntimeException('Not implemented');
        }

        public function lastInsertId(): int
        {
            return 456;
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
    };

    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);

    $user = new RepositoryTestUser();
    $user->name = 'New User';
    $user->email = 'new@example.com';
    $user->isActive = true;

    expect($user->id)->toBeNull();

    $repository->save($user);

    expect($user->id)->toBe(456);
});

it('deletes entity with delete()', function (): void {
    $executedSql = [];
    $executedBindings = [];

    $connection = new class ($executedSql, $executedBindings) implements ConnectionInterface
    {
        private bool $firstQuery = true;

        public function __construct(
            private array &$executedSql,
            private array &$executedBindings,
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
            if ($this->firstQuery) {
                $this->firstQuery = false;

                return [
                    ['id' => 5, 'name' => 'ToDelete', 'email_address' => 'del@example.com', 'is_active' => 1],
                ];
            }

            return [];
        }

        public function execute(
            string $sql,
            array $bindings = [],
        ): int {
            $this->executedSql[] = $sql;
            $this->executedBindings[] = $bindings;

            return 1;
        }

        public function prepare(
            string $sql,
        ): StatementInterface {
            throw new RuntimeException('Not implemented');
        }

        public function lastInsertId(): int
        {
            return 0;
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
    };

    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);

    $user = $repository->find(5);
    $repository->delete($user);

    expect($executedSql)->toHaveCount(1)
        ->and($executedSql[0])->toContain('DELETE FROM')
        ->and($executedSql[0])->toContain('users')
        ->and($executedBindings[0])->toBe([5]);
});

it('provides query() method returning QueryBuilder for custom queries', function (): void {
    $connection = createMockConnection();
    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $queryBuilderFactory = createMockQueryBuilderFactory($connection);

    $repository = new UserRepository($connection, $metadataFactory, $hydrator, $queryBuilderFactory);

    $queryBuilder = $repository->query();

    expect($queryBuilder)->toBeInstanceOf(QueryBuilderInterface::class);
});

it('hydrates results from query() automatically', function (): void {
    $connection = createMockConnection([
        ['id' => 1, 'name' => 'QueryUser', 'email_address' => 'query@example.com', 'is_active' => 1],
    ]);
    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $queryBuilderFactory = createMockQueryBuilderFactory($connection);

    $repository = new UserRepository($connection, $metadataFactory, $hydrator, $queryBuilderFactory);

    // The repository should provide a way to execute custom queries and get hydrated entities
    $users = $repository->query()
        ->where('name', '=', 'QueryUser')
        ->getEntities();

    $array = $users->toArray();
    expect($users)->toHaveCount(1)
        ->and($array[0])->toBeInstanceOf(RepositoryTestUser::class)
        ->and($array[0]->name)->toBe('QueryUser');
});

it('supports count() method returning total count', function (): void {
    $connection = new class () implements ConnectionInterface
    {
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
            if (str_contains($sql, 'COUNT(*)')) {
                return [['aggregate' => 42]];
            }

            return [];
        }

        public function execute(
            string $sql,
            array $bindings = [],
        ): int {
            return 0;
        }

        public function prepare(
            string $sql,
        ): StatementInterface {
            throw new RuntimeException('Not implemented');
        }

        public function lastInsertId(): int
        {
            return 0;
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
    };

    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);

    expect($repository->count())->toBe(42);
});

it('supports exists(id) method returning boolean', function (): void {
    $queryCount = 0;

    $connection = new class ($queryCount) implements ConnectionInterface
    {
        public function __construct(
            private int &$queryCount,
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
            $this->queryCount++;

            // First call (id=1) returns exists, second call (id=999) returns not exists
            if (
                $this->queryCount === 1
                && $bindings[0] === 1
            ) {
                return [['id' => 1, 'name' => 'Exists', 'email_address' => 'exists@example.com', 'is_active' => 1]];
            }

            return [];
        }

        public function execute(
            string $sql,
            array $bindings = [],
        ): int {
            return 0;
        }

        public function prepare(
            string $sql,
        ): StatementInterface {
            throw new RuntimeException('Not implemented');
        }

        public function lastInsertId(): int
        {
            return 0;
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
    };

    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $repository = new UserRepository($connection, $metadataFactory, $hydrator);

    expect($repository->exists(1))->toBeTrue()
        ->and($repository->exists(999))->toBeFalse();
});

// --- Regression tests: registerOriginalValues after insert/update ---

describe('register original values after insert and update', function (): void {
    it('persists update when entity is mutated and saved after initial insert in same request', function (): void {
        $connection = createStorageConnection();

        $metadataFactory = new EntityMetadataFactory();
        $hydrator = new EntityHydrator();
        $repository = new UserRepository($connection, $metadataFactory, $hydrator);

        $user = new RepositoryTestUser();
        $user->name = 'Alice';
        $user->email = 'alice@example.com';
        $user->isActive = true;

        $repository->save($user);

        expect($user->id)->not->toBeNull();

        $user->name = 'Alice Updated';
        $repository->save($user);

        $found = $repository->find($user->id);

        expect($found)->not->toBeNull()
            ->and($found->name)->toBe('Alice Updated');
    });

    it('persists multiple sequential updates on an entity inserted in the same request', function (): void {
        $connection = createStorageConnection();

        $metadataFactory = new EntityMetadataFactory();
        $hydrator = new EntityHydrator();
        $repository = new UserRepository($connection, $metadataFactory, $hydrator);

        $user = new RepositoryTestUser();
        $user->name = 'Bob';
        $user->email = 'bob@example.com';
        $user->isActive = true;

        $repository->save($user);

        $user->name = 'Bob v2';
        $repository->save($user);

        $user->name = 'Bob v3';
        $repository->save($user);

        $found = $repository->find($user->id);

        expect($found)->not->toBeNull()
            ->and($found->name)->toBe('Bob v3');
    });

    it('does not execute SQL on save when no properties have changed since last insert', function (): void {
        $sqlLog = [];
        $connection = createStorageConnection($sqlLog);

        $metadataFactory = new EntityMetadataFactory();
        $hydrator = new EntityHydrator();
        $repository = new UserRepository($connection, $metadataFactory, $hydrator);

        $user = new RepositoryTestUser();
        $user->name = 'Carol';
        $user->email = 'carol@example.com';
        $user->isActive = false;

        $repository->save($user);

        $insertCount = count($sqlLog);

        // save again with no changes
        $repository->save($user);

        expect(count($sqlLog))->toBe($insertCount);
    });

    it('does not execute SQL on save when no properties have changed since last update', function (): void {
        $sqlLog = [];
        $connection = createStorageConnection($sqlLog);

        $metadataFactory = new EntityMetadataFactory();
        $hydrator = new EntityHydrator();
        $repository = new UserRepository($connection, $metadataFactory, $hydrator);

        $user = new RepositoryTestUser();
        $user->name = 'Dave';
        $user->email = 'dave@example.com';
        $user->isActive = true;

        $repository->save($user);

        $user->name = 'Dave Updated';
        $repository->save($user);

        $afterUpdateCount = count($sqlLog);

        // save again with no changes
        $repository->save($user);

        expect(count($sqlLog))->toBe($afterUpdateCount);
    });

    it('registers original values after insert for entities with non-auto-increment primary keys', function (): void {
        $connection = createStorageConnection();

        $metadataFactory = new EntityMetadataFactory();
        $hydrator = new EntityHydrator();
        $repository = new UserRepository($connection, $metadataFactory, $hydrator);

        $user = new RepositoryTestUser();
        $user->name = 'Eve';
        $user->email = 'eve@example.com';
        $user->isActive = true;

        $repository->save($user);

        $user->name = 'Eve Updated';
        $repository->save($user);

        $found = $repository->find($user->id);

        expect($found)->not->toBeNull()
            ->and($found->name)->toBe('Eve Updated');
    });
});

// Helper function to create mock connection

function createMockConnection(
    array $queryResult = [],
): ConnectionInterface {
    return new readonly class ($queryResult) implements ConnectionInterface
    {
        public function __construct(
            private array $queryResult,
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
            return $this->queryResult;
        }

        public function execute(
            string $sql,
            array $bindings = [],
        ): int {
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
    };
}

// Helper function to create mock query builder

function createMockQueryBuilder(
    ConnectionInterface $connection,
    bool &$countCalled = false,
): QueryBuilderInterface {
    return new class ($connection, $countCalled) implements QueryBuilderInterface
    {
        private string $table = '';

        /** @var array<array{column: string, operator: string, value: mixed}> */
        private array $wheres = [];

        public function __construct(
            private readonly ConnectionInterface $connection,
            private bool &$countCalled,
        ) {}

        public function table(
            string $table,
            ?string $alias = null,
        ): static {
            $this->table = $table;

            return $this;
        }

        public function select(
            string ...$columns,
        ): static {
            return $this;
        }

        public function where(
            string $column,
            string $operator,
            mixed $value,
        ): static {
            $this->wheres[] = ['column' => $column, 'operator' => $operator, 'value' => $value];

            return $this;
        }

        public function whereIn(
            string $column,
            array $values,
        ): static {
            return $this;
        }

        public function whereNull(
            string $column,
        ): static {
            return $this;
        }

        public function whereNotNull(
            string $column,
        ): static {
            return $this;
        }

        public function whereJsonContains(
            string $path,
            mixed $value,
        ): static {
            return $this;
        }

        public function whereJsonExists(
            string $path,
        ): static {
            return $this;
        }

        public function whereJsonMissing(
            string $path,
        ): static {
            return $this;
        }

        public function whereNotIn(
            string $column,
            array $values,
        ): static {
            return $this;
        }

        public function whereColumn(
            string $first,
            string $operator,
            string $second,
        ): static {
            return $this;
        }

        public function whereExists(
            callable|QueryBuilderInterface $subquery,
        ): static {
            return $this;
        }

        public function whereNotExists(
            callable|QueryBuilderInterface $subquery,
        ): static {
            return $this;
        }

        public function orWhere(
            string $column,
            string $operator,
            mixed $value,
        ): static {
            return $this;
        }

        public function join(
            string $table,
            string $first,
            string $operator,
            string $second,
        ): static {
            return $this;
        }

        public function leftJoin(
            string $table,
            string $first,
            string $operator,
            string $second,
        ): static {
            return $this;
        }

        public function rightJoin(
            string $table,
            string $first,
            string $operator,
            string $second,
        ): static {
            return $this;
        }

        public function orderBy(
            string $column,
            SortDirection $direction = SortDirection::Ascending,
        ): static {
            return $this;
        }

        public function orderByRaw(
            string $expression,
            SortDirection $direction = SortDirection::Ascending,
        ): static {
            return $this;
        }

        public function selectRaw(
            string $expression,
            array $bindings = [],
        ): static {
            return $this;
        }

        public function whereRaw(
            string $expression,
            array $bindings = [],
        ): static {
            return $this;
        }

        public function limit(
            int $limit,
        ): static {
            return $this;
        }

        public function offset(
            int $offset,
        ): static {
            return $this;
        }

        public function distinct(): static
        {
            return $this;
        }

        public function union(
            QueryBuilderInterface $other,
        ): static {
            return $this;
        }

        public function unionAll(
            QueryBuilderInterface $other,
        ): static {
            return $this;
        }

        public function getColumnCount(): int
        {
            return 1;
        }

        public function compileSubquery(
            array &$bindings,
        ): string {
            return '';
        }

        public function get(): array
        {
            // Use the connection to execute the query
            $sql = sprintf('SELECT * FROM %s', $this->table);

            return $this->connection->query($sql);
        }

        public function first(): ?array
        {
            $results = $this->get();

            return $results[0] ?? null;
        }

        public function insert(
            array $data,
            ?string $primaryKey = null,
        ): int {
            return 1;
        }

        public function update(
            array $data,
        ): int {
            return 1;
        }

        public function updateReturning(
            array $data,
            array $columns,
        ): array {
            return [];
        }

        public function increment(
            string $column,
            int|float $amount = 1,
        ): int {
            return 1;
        }

        public function delete(): int
        {
            return 1;
        }

        public function count(
            ?string $column = null,
        ): int {
            $this->countCalled = true;

            return 7;
        }

        public function raw(
            string $sql,
            array $bindings = [],
        ): array {
            return $this->connection->query($sql, $bindings);
        }

        public function lockForUpdate(): static
        {
            return $this;
        }

        public function sharedLock(): static
        {
            return $this;
        }

        public function skipLocked(): static
        {
            return $this;
        }

        public function noWait(): static
        {
            return $this;
        }

        public function upsert(
            array $rows,
            array $uniqueBy,
            ?array $update = null,
        ): int {
            return count($rows);
        }

        public function groupBy(
            string ...$columns,
        ): static {
            return $this;
        }

        public function having(
            string $expression,
            array $bindings = [],
        ): static {
            return $this;
        }

        public function min(
            string $column,
        ): int|float|null {
            return null;
        }

        public function max(
            string $column,
        ): int|float|null {
            return null;
        }

        public function sum(
            string $column,
        ): int|float|null {
            return null;
        }

        public function avg(
            string $column,
        ): int|float|null {
            return null;
        }
    };
}

function createMockQueryBuilderFactory(
    ConnectionInterface $connection,
): QueryBuilderFactoryInterface {
    return new readonly class ($connection) implements QueryBuilderFactoryInterface
    {
        public function __construct(
            private ConnectionInterface $connection,
        ) {}

        public function create(): QueryBuilderInterface
        {
            return createMockQueryBuilder($this->connection);
        }
    };
}

/**
 * Create a stateful in-memory storage connection for regression tests.
 * Supports INSERT (auto-increment id), UPDATE (dirty fields), and SELECT by id.
 *
 * @param array<array{sql: string, bindings: array<mixed>}> $sqlLog Optional reference to log all executed SQL
 */
function createStorageConnection(
    array &$sqlLog = [],
): ConnectionInterface {
    $storage = [];
    $nextId = 1;

    return new class ($storage, $nextId, $sqlLog) implements ConnectionInterface
    {
        public function __construct(
            private array &$storage,
            private int &$nextId,
            private array &$sqlLog,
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
            if (
                str_contains($sql, 'WHERE "id" = ?')
                && count($bindings) > 0
            ) {
                $id = $bindings[0];

                return isset($this->storage[$id]) ? [$this->storage[$id]] : [];
            }

            return array_values($this->storage);
        }

        public function execute(
            string $sql,
            array $bindings = [],
        ): int {
            $this->sqlLog[] = ['sql' => $sql, 'bindings' => $bindings];

            if (str_starts_with($sql, 'INSERT INTO "users"')) {
                $id = $this->nextId++;
                $this->storage[$id] = [
                    'id' => $id,
                    'name' => '',
                    'email_address' => '',
                    'is_active' => false,
                ];

                // Map positional bindings to columns parsed from SQL
                preg_match('/\(([^)]+)\)\s+VALUES/', $sql, $matches);
                $columns = array_map(
                    fn (string $column): string => trim($column, ' "'),
                    explode(',', $matches[1] ?? ''),
                );
                foreach ($columns as $i => $col) {
                    $this->storage[$id][$col] = $bindings[$i] ?? null;
                }

                return 1;
            }

            if (str_starts_with($sql, 'UPDATE "users"')) {
                $id = end($bindings);

                if (!isset($this->storage[$id])) {
                    return 0;
                }

                // Parse SET clause: "col1 = ?, col2 = ?"
                preg_match('/SET (.+) WHERE/', $sql, $setMatch);
                $setPairs = array_map('trim', explode(',', $setMatch[1] ?? ''));
                $updateBindings = array_slice($bindings, 0, count($setPairs));

                foreach ($setPairs as $i => $pair) {
                    preg_match('/^"([^"]+)"\s*=\s*\?$/', $pair, $colMatch);
                    $col = $colMatch[1] ?? null;

                    if ($col !== null) {
                        $this->storage[$id][$col] = $updateBindings[$i];
                    }
                }

                return 1;
            }

            return 0;
        }

        public function prepare(
            string $sql,
        ): StatementInterface {
            throw new RuntimeException('Not implemented');
        }

        public function lastInsertId(): int
        {
            return $this->nextId - 1;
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
    };
}

// Helper: create a spy connection that records all SQL and bindings
function createSpyConnection(
    array &$sqlLog,
    array $queryResults = [],
): ConnectionInterface {
    return new class ($sqlLog, $queryResults) implements ConnectionInterface
    {
        private int $queryIndex = 0;

        public function __construct(
            private array &$sqlLog,
            private readonly array $queryResults,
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
            $this->sqlLog[] = ['sql' => $sql, 'bindings' => $bindings];
            $result = $this->queryResults[$this->queryIndex] ?? [];
            $this->queryIndex++;

            return $result;
        }

        public function execute(
            string $sql,
            array $bindings = [],
        ): int {
            $this->sqlLog[] = ['sql' => $sql, 'bindings' => $bindings];

            return 1;
        }

        public function prepare(
            string $sql,
        ): StatementInterface {
            throw new RuntimeException('Not implemented');
        }

        public function lastInsertId(): int
        {
            return 0;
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
    };
}

// Entity with a non-default PK column name for fallback-removal tests
#[Table('orders')]
class OrderWithCustomPk extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true, name: 'order_uuid')]
    public ?int $orderUuid = null;

    #[Column]
    public string $status = 'pending';
}

class OrderRepository extends Repository
{
    protected const string ENTITY_CLASS = OrderWithCustomPk::class;

    public function exposeIsColumnUnique(
        string $column,
        mixed $value,
        ?int $excludeId = null,
    ): bool {
        return $this->isColumnUnique($column, $value, $excludeId);
    }
}

it('it no longer falls back to the literal \'id\' column name in Repository::find', function (): void {
    $sqlLog = [];
    $connection = createSpyConnection($sqlLog, [[
        ['order_uuid' => 5, 'status' => 'shipped'],
    ]]);
    $repository = new OrderRepository($connection, new EntityMetadataFactory(), new EntityHydrator());

    $repository->find(5);

    expect($sqlLog[0]['sql'])->toContain('"order_uuid" = ?')
        ->and($sqlLog[0]['sql'])->not->toContain('WHERE "id" = ?');
});

it('it no longer falls back to the literal \'id\' column name in Repository::save update path', function (): void {
    $sqlLog = [];
    $connection = createSpyConnection($sqlLog, [
        [['order_uuid' => 3, 'status' => 'pending']],
    ]);
    $repository = new OrderRepository($connection, new EntityMetadataFactory(), new EntityHydrator());

    $entity = $repository->find(3);
    $entity->status = 'shipped';
    $repository->save($entity);

    $updateSql = array_values(array_filter($sqlLog, fn ($entry) => str_starts_with($entry['sql'], 'UPDATE')));
    expect($updateSql[0]['sql'])->toContain('WHERE "order_uuid" = ?')
        ->and($updateSql[0]['sql'])->not->toContain('WHERE "id" = ?');
});

it('it no longer falls back to the literal \'id\' column name in Repository::delete', function (): void {
    $sqlLog = [];
    $connection = createSpyConnection($sqlLog, [
        [['order_uuid' => 7, 'status' => 'pending']],
    ]);
    $repository = new OrderRepository($connection, new EntityMetadataFactory(), new EntityHydrator());

    $entity = $repository->find(7);
    $repository->delete($entity);

    $deleteSql = array_values(array_filter($sqlLog, fn ($entry) => str_starts_with($entry['sql'], 'DELETE')));
    expect($deleteSql[0]['sql'])->toContain('WHERE "order_uuid" = ?')
        ->and($deleteSql[0]['sql'])->not->toContain('WHERE "order_id" = ?');
});

it(
    'it no longer hardcodes \'id\' in Repository::isColumnUnique exclude clause — uses the real PK column',
    function (): void {
        $sqlLog = [];
        $connection = createSpyConnection($sqlLog, [[]]);
        $repository = new OrderRepository($connection, new EntityMetadataFactory(), new EntityHydrator());

        $repository->exposeIsColumnUnique('status', 'shipped', 42);

        expect($sqlLog[0]['sql'])->toContain('AND "order_uuid" != ?')
            ->and($sqlLog[0]['sql'])->not->toContain('AND "status" != ?');
    },
);

it('continues to work for entities that DO declare a primary key explicitly', function (): void {
    $connection = createMockConnection([
        [
            'id' => 1,
            'name' => 'Alice',
            'email_address' => 'alice@example.com',
            'is_active' => 1,
        ],
    ]);
    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();
    $repository = new UserRepository($connection, $metadataFactory, $hydrator);

    $user = $repository->find(1);

    expect($user)->toBeInstanceOf(RepositoryTestUser::class)
        ->and($user->id)->toBe(1)
        ->and($user->name)->toBe('Alice');
});

it('Repository::count() delegates to the builder without duplicating logic', function (): void {
    $builderCountCalled = false;
    $rawQueryCalled = false;

    $connection = new class ($rawQueryCalled) implements ConnectionInterface
    {
        public function __construct(private bool &$rawQueryCalled) {}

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
            $this->rawQueryCalled = true;

            return [['aggregate' => 99]];
        }

        public function execute(
            string $sql,
            array $bindings = [],
        ): int {
            return 0;
        }

        public function prepare(
            string $sql,
        ): StatementInterface {
            throw new RuntimeException('Not implemented');
        }

        public function lastInsertId(): int
        {
            return 0;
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
    };

    $queryBuilderFactory = new class ($builderCountCalled, $connection) implements QueryBuilderFactoryInterface
    {
        public function __construct(
            private bool &$builderCountCalled,
            private readonly ConnectionInterface $connection,
        ) {}

        public function create(): QueryBuilderInterface
        {
            return createMockQueryBuilder($this->connection, $this->builderCountCalled);
        }
    };

    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();
    $repository = new UserRepository($connection, $metadataFactory, $hydrator, $queryBuilderFactory);

    $result = $repository->count();

    // count() routed through the builder, not raw SQL
    expect($builderCountCalled)->toBeTrue()
        ->and($rawQueryCalled)->toBeFalse()
        ->and($result)->toBe(7);
});

// --- Companion / extender INSERT+UPDATE tests ---

describe('companion insert and update', function (): void {
    /**
     * Helper: create a spy connection that records execute() SQL.
     */
    function createAccountSpyConnection(
        array &$sqlLog,
        int $lastInsertId = 1,
    ): ConnectionInterface {
        return new class ($sqlLog, $lastInsertId) implements ConnectionInterface
        {
            public function __construct(
                private array &$sqlLog,
                private readonly int $lastInsertId,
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
                return [];
            }

            public function execute(
                string $sql,
                array $bindings = [],
            ): int {
                $this->sqlLog[] = ['sql' => $sql, 'bindings' => $bindings];

                return 1;
            }

            public function prepare(
                string $sql,
            ): StatementInterface {
                throw new RuntimeException('Not implemented');
            }

            public function lastInsertId(): int
            {
                return $this->lastInsertId;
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
        };
    }

    it('inserts a parent entity without companions using only parent columns', function (): void {
        $sqlLog = [];
        $connection = createAccountSpyConnection($sqlLog);
        $metadataFactory = new EntityMetadataFactory();
        $hydrator = new EntityHydrator($metadataFactory);
        $repository = new AccountRepository($connection, $metadataFactory, $hydrator);

        $account = new RepositoryTestAccount();
        $account->username = 'alice';

        $repository->save($account);

        expect($sqlLog)->toHaveCount(1)
            ->and($sqlLog[0]['sql'])->toContain('INSERT INTO "accounts"')
            ->and($sqlLog[0]['sql'])->toContain('username')
            ->and($sqlLog[0]['sql'])->not->toContain('bio')
            ->and($sqlLog[0]['sql'])->not->toContain('website');
    });

    it(
        'inserts a parent entity with one attached companion using merged columns in a single INSERT',
        function (): void {
            $sqlLog = [];
            $connection = createAccountSpyConnection($sqlLog);
            $metadataFactory = new EntityMetadataFactory();
            $hydrator = new EntityHydrator($metadataFactory);
            $repository = new AccountRepository($connection, $metadataFactory, $hydrator);

            $account = new RepositoryTestAccount();
            $account->username = 'bob';

            $profile = new RepositoryTestAccountProfile();
            $profile->bio = 'Hello';
            $profile->website = 'https://example.com';
            $account->attachCompanion($profile);

            $repository->save($account);

            expect($sqlLog)->toHaveCount(1)
                ->and($sqlLog[0]['sql'])->toContain('INSERT INTO "accounts"')
                ->and($sqlLog[0]['sql'])->toContain('username')
                ->and($sqlLog[0]['sql'])->toContain('bio')
                ->and($sqlLog[0]['sql'])->toContain('website');
        },
    );

    it('inserts a parent entity with multiple attached companions using all merged columns', function (): void {
        $sqlLog = [];
        $connection = createAccountSpyConnection($sqlLog);
        $metadataFactory = new EntityMetadataFactory();
        $hydrator = new EntityHydrator($metadataFactory);
        $repository = new AccountRepository($connection, $metadataFactory, $hydrator);

        $account = new RepositoryTestAccount();
        $account->username = 'carol';

        $profile = new RepositoryTestAccountProfile();
        $profile->bio = 'Bio';
        $profile->website = 'https://carol.dev';
        $account->attachCompanion($profile);

        $settings = new RepositoryTestAccountSettings();
        $settings->notifications = true;
        $account->attachCompanion($settings);

        $repository->save($account);

        expect($sqlLog)->toHaveCount(1)
            ->and($sqlLog[0]['sql'])->toContain('INSERT INTO "accounts"')
            ->and($sqlLog[0]['sql'])->toContain('username')
            ->and($sqlLog[0]['sql'])->toContain('bio')
            ->and($sqlLog[0]['sql'])->toContain('website')
            ->and($sqlLog[0]['sql'])->toContain('notifications');
    });

    it('sets the auto-increment id on the parent after insert when companions are attached', function (): void {
        $sqlLog = [];
        $connection = createAccountSpyConnection($sqlLog, lastInsertId: 99);
        $metadataFactory = new EntityMetadataFactory();
        $hydrator = new EntityHydrator($metadataFactory);
        $repository = new AccountRepository($connection, $metadataFactory, $hydrator);

        $account = new RepositoryTestAccount();
        $account->username = 'dave';

        $profile = new RepositoryTestAccountProfile();
        $profile->bio = 'Dev';
        $profile->website = 'https://dave.io';
        $account->attachCompanion($profile);

        expect($account->id)->toBeNull();

        $repository->save($account);

        expect($account->id)->toBe(99);
    });

    it('registers originalValues on each attached companion after insert', function (): void {
        $sqlLog = [];
        $connection = createAccountSpyConnection($sqlLog);
        $metadataFactory = new EntityMetadataFactory();
        $hydrator = new EntityHydrator($metadataFactory);
        $repository = new AccountRepository($connection, $metadataFactory, $hydrator);

        $account = new RepositoryTestAccount();
        $account->username = 'eve';

        $profile = new RepositoryTestAccountProfile();
        $profile->bio = 'Original bio';
        $profile->website = 'https://eve.dev';
        $account->attachCompanion($profile);

        $repository->save($account);

        // After INSERT, profile should have originalValues registered so it is
        // not dirty on its own (no net change since insert).
        $originalValues = $hydrator->getOriginalValues($profile);

        expect($originalValues)->not->toBeEmpty()
            ->and($originalValues['bio'])->toBe('Original bio');
    });

    it('updates a parent entity with no companion changes using only parent dirty columns', function (): void {
        $sqlLog = [];
        $connection = createAccountSpyConnection($sqlLog);
        $metadataFactory = new EntityMetadataFactory();
        $hydrator = new EntityHydrator($metadataFactory);
        $repository = new AccountRepository($connection, $metadataFactory, $hydrator);

        $account = new RepositoryTestAccount();
        $account->username = 'frank';

        $profile = new RepositoryTestAccountProfile();
        $profile->bio = 'Bio';
        $profile->website = 'https://frank.io';
        $account->attachCompanion($profile);

        // INSERT
        $repository->save($account);
        $sqlLog = [];

        // Only change the parent's field
        $account->username = 'frank-updated';
        $repository->save($account);

        expect($sqlLog)->toHaveCount(1)
            ->and($sqlLog[0]['sql'])->toContain('UPDATE "accounts"')
            ->and($sqlLog[0]['sql'])->toContain('username')
            ->and($sqlLog[0]['sql'])->not->toContain('bio')
            ->and($sqlLog[0]['sql'])->not->toContain('website');
    });

    it('updates a parent entity and a dirty companion field in a single UPDATE', function (): void {
        $sqlLog = [];
        $connection = createAccountSpyConnection($sqlLog);
        $metadataFactory = new EntityMetadataFactory();
        $hydrator = new EntityHydrator($metadataFactory);
        $repository = new AccountRepository($connection, $metadataFactory, $hydrator);

        $account = new RepositoryTestAccount();
        $account->username = 'grace';

        $profile = new RepositoryTestAccountProfile();
        $profile->bio = 'Old bio';
        $profile->website = 'https://grace.io';
        $account->attachCompanion($profile);

        $repository->save($account);
        $sqlLog = [];

        $account->username = 'grace-updated';
        $profile->bio = 'New bio';
        $repository->save($account);

        expect($sqlLog)->toHaveCount(1)
            ->and($sqlLog[0]['sql'])->toContain('UPDATE "accounts"')
            ->and($sqlLog[0]['sql'])->toContain('username')
            ->and($sqlLog[0]['sql'])->toContain('bio');
    });

    it('skips a companion update when that companion has no dirty properties', function (): void {
        $sqlLog = [];
        $connection = createAccountSpyConnection($sqlLog);
        $metadataFactory = new EntityMetadataFactory();
        $hydrator = new EntityHydrator($metadataFactory);
        $repository = new AccountRepository($connection, $metadataFactory, $hydrator);

        $account = new RepositoryTestAccount();
        $account->username = 'hank';

        $profile = new RepositoryTestAccountProfile();
        $profile->bio = 'Bio';
        $profile->website = 'https://hank.io';
        $account->attachCompanion($profile);

        $repository->save($account);
        $sqlLog = [];

        // Only change parent, companion is unchanged
        $account->username = 'hank-updated';
        $repository->save($account);

        expect($sqlLog)->toHaveCount(1)
            ->and($sqlLog[0]['sql'])->toContain('UPDATE "accounts"')
            ->and($sqlLog[0]['sql'])->not->toContain('bio')
            ->and($sqlLog[0]['sql'])->not->toContain('website');
    });

    it('writes the columns of a companion attached to a saved entity in the same UPDATE', function (): void {
        $sqlLog = [];
        $connection = createAccountSpyConnection($sqlLog);
        $metadataFactory = new EntityMetadataFactory();
        $hydrator = new EntityHydrator($metadataFactory);
        $repository = new AccountRepository($connection, $metadataFactory, $hydrator);

        // A loaded account without a companion (the extension columns were not in the row)
        $account = new RepositoryTestAccount();
        $account->username = 'ivan';
        $reflection = new ReflectionClass($account);
        $reflection->getProperty('id')->setValue($account, 5);
        $hydrator->registerOriginalValues($account, $metadataFactory->parse(RepositoryTestAccount::class));

        $sqlLog = [];

        $profile = new RepositoryTestAccountProfile();
        $profile->bio = 'Bio';
        $profile->website = 'https://ivan.io';
        $account->attachCompanion($profile);

        $account->username = 'ivan-updated';
        $repository->save($account);
        $afterFirstSave = $sqlLog;

        $sqlLog = [];
        $repository->save($account);

        expect($afterFirstSave)->toHaveCount(1)
            ->and($afterFirstSave[0]['sql'])->toContain('UPDATE "accounts"')
            ->and($afterFirstSave[0]['sql'])->toContain('username')
            ->and($afterFirstSave[0]['sql'])->toContain('bio')
            ->and($afterFirstSave[0]['sql'])->toContain('website')
            ->and($sqlLog)->toBeEmpty();
    });

    it('preserves WHERE clause using parent primary key when companions are present', function (): void {
        $sqlLog = [];
        $connection = createAccountSpyConnection($sqlLog, lastInsertId: 42);
        $metadataFactory = new EntityMetadataFactory();
        $hydrator = new EntityHydrator($metadataFactory);
        $repository = new AccountRepository($connection, $metadataFactory, $hydrator);

        $account = new RepositoryTestAccount();
        $account->username = 'judy';

        $profile = new RepositoryTestAccountProfile();
        $profile->bio = 'Bio';
        $profile->website = 'https://judy.io';
        $account->attachCompanion($profile);

        $repository->save($account);
        $sqlLog = [];

        $account->username = 'judy-updated';
        $profile->bio = 'New bio';
        $repository->save($account);

        expect($sqlLog)->toHaveCount(1)
            ->and($sqlLog[0]['sql'])->toContain('WHERE "id" = ?')
            ->and($sqlLog[0]['bindings'])->toContain(42);
    });

    it('updates originalValues snapshot on each companion after update', function (): void {
        $sqlLog = [];
        $connection = createAccountSpyConnection($sqlLog);
        $metadataFactory = new EntityMetadataFactory();
        $hydrator = new EntityHydrator($metadataFactory);
        $repository = new AccountRepository($connection, $metadataFactory, $hydrator);

        $account = new RepositoryTestAccount();
        $account->username = 'kate';

        $profile = new RepositoryTestAccountProfile();
        $profile->bio = 'First bio';
        $profile->website = 'https://kate.io';
        $account->attachCompanion($profile);

        $repository->save($account);

        $profile->bio = 'Second bio';
        $repository->save($account);

        // After the UPDATE the companion's snapshot should be refreshed; a second
        // save with no further change should produce no SQL.
        $sqlLog = [];
        $repository->save($account);

        expect($sqlLog)->toBeEmpty();
    });

    it(
        'inserts a parent with a freshly-attached (never-hydrated) companion and registers original values on the companion after INSERT',
        function (): void {
            $sqlLog = [];
            $connection = createAccountSpyConnection($sqlLog, lastInsertId: 7);
            $metadataFactory = new EntityMetadataFactory();
            $hydrator = new EntityHydrator($metadataFactory);
            $repository = new AccountRepository($connection, $metadataFactory, $hydrator);

            $account = new RepositoryTestAccount();
            $account->username = 'leo';

            $profile = new RepositoryTestAccountProfile();
            $profile->bio = 'Fresh bio';
            $profile->website = 'https://leo.dev';
            $account->attachCompanion($profile);

            $repository->save($account);

            // The companion was freshly constructed — after INSERT it must have
            // originalValues so subsequent updates diff correctly.
            $originalValues = $hydrator->getOriginalValues($profile);

            expect($originalValues)->not->toBeEmpty()
                ->and($originalValues['bio'])->toBe('Fresh bio')
                ->and($originalValues['website'])->toBe('https://leo.dev');
        },
    );

    it(
        'throws RepositoryException when constructing a Repository whose ENTITY_CLASS is an extender',
        function (): void {
            $ignored = [];
            $connection = createAccountSpyConnection($ignored);
            $metadataFactory = new EntityMetadataFactory();
            $hydrator = new EntityHydrator($metadataFactory);

            expect(fn () => new ExtenderRepository($connection, $metadataFactory, $hydrator))
                ->toThrow(RepositoryException::class, 'has no primary key of its own');
        },
    );

    it(
        'throws BatchInsertException when insertBatch is called with entities that have companions attached',
        function (): void {
            $ignored = [];
            $connection = createAccountSpyConnection($ignored);
            $metadataFactory = new EntityMetadataFactory();
            $hydrator = new EntityHydrator($metadataFactory);
            $repository = new AccountRepository($connection, $metadataFactory, $hydrator);

            $account = new RepositoryTestAccount();
            $account->username = 'mike';

            $profile = new RepositoryTestAccountProfile();
            $profile->bio = 'Bio';
            $profile->website = 'https://mike.io';
            $account->attachCompanion($profile);

            expect(fn () => $repository->insertBatch([$account]))
                ->toThrow(BatchInsertException::class, 'companions');
        },
    );
});

#[Table('generated_tokens')]
class RepositoryTestGeneratedKeyToken extends Entity
{
    #[Column(primaryKey: true, type: 'uuid', default: 'gen_random_uuid()', generated: true)]
    public ?string $id;

    #[Column]
    public string $name = '';
}

/**
 * @extends Repository<RepositoryTestGeneratedKeyToken>
 */
class RepositoryTestGeneratedKeyTokenRepository extends Repository
{
    protected const string ENTITY_CLASS = RepositoryTestGeneratedKeyToken::class;
}

#[Table('plain_tokens')]
class RepositoryTestPlainKeyToken extends Entity
{
    #[Column(primaryKey: true)]
    public ?string $id;

    #[Column]
    public string $name = '';
}

/**
 * @extends Repository<RepositoryTestPlainKeyToken>
 */
class RepositoryTestPlainKeyTokenRepository extends Repository
{
    protected const string ENTITY_CLASS = RepositoryTestPlainKeyToken::class;
}

/**
 * A connection that logs every statement and answers query() with the given rows.
 *
 * @param list<array{type: string, sql: string, bindings: array<mixed>}> $sqlLog
 * @param list<array<string, mixed>> $queryRows
 */
function createReturningSpyConnection(
    array &$sqlLog,
    bool $supportsReturning,
    array $queryRows = [],
): ConnectionInterface {
    return new class ($sqlLog, $supportsReturning, $queryRows) implements ConnectionInterface
    {
        public function __construct(
            private array &$sqlLog,
            private readonly bool $supportsReturning,
            private readonly array $queryRows,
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
            $this->sqlLog[] = ['type' => 'query', 'sql' => $sql, 'bindings' => $bindings];

            return $this->queryRows;
        }

        public function execute(
            string $sql,
            array $bindings = [],
        ): int {
            $this->sqlLog[] = ['type' => 'execute', 'sql' => $sql, 'bindings' => $bindings];

            return 1;
        }

        public function prepare(
            string $sql,
        ): StatementInterface {
            throw new RuntimeException('Not implemented');
        }

        public function lastInsertId(): int
        {
            throw new RuntimeException('lastInsertId() must not be called for a generated key');
        }

        public function driverName(): string
        {
            return $this->supportsReturning ? 'pgsql' : 'mysql';
        }

        public function supportsReturning(): bool
        {
            return $this->supportsReturning;
        }

        public function quoteIdentifier(
            string $identifier,
        ): string {
            return '"' . str_replace('"', '""', $identifier) . '"';
        }
    };
}

describe('database-generated primary keys', function (): void {
    beforeEach(function (): void {
        $this->metadataFactory = new EntityMetadataFactory();
        $this->hydrator = new EntityHydrator($this->metadataFactory);
        $this->sqlLog = [];
        $this->uuid = '6f1c9a52-8a43-4b8e-9f3d-2c7b1e5a0d94';
    });

    it('omits an unset generated key from the INSERT and reads it back with RETURNING', function (): void {
        $connection = createReturningSpyConnection($this->sqlLog, true, [['id' => $this->uuid]]);
        $repository = new RepositoryTestGeneratedKeyTokenRepository(
            $connection,
            $this->metadataFactory,
            $this->hydrator,
        );
        $token = new RepositoryTestGeneratedKeyToken();
        $token->name = 'api';

        $repository->save($token);

        expect($this->sqlLog)->toBe([[
            'type' => 'query',
            'sql' => 'INSERT INTO "generated_tokens" ("name") VALUES (?) RETURNING "id"',
            'bindings' => ['api'],
        ]])
            ->and($token->id)->toBe($this->uuid);
    });

    it('omits a null generated key from the INSERT and reads it back with RETURNING', function (): void {
        $connection = createReturningSpyConnection($this->sqlLog, true, [['id' => $this->uuid]]);
        $repository = new RepositoryTestGeneratedKeyTokenRepository(
            $connection,
            $this->metadataFactory,
            $this->hydrator,
        );
        $token = new RepositoryTestGeneratedKeyToken();
        $token->id = null;
        $token->name = 'api';

        $repository->save($token);

        expect($this->sqlLog[0]['sql'])->toBe('INSERT INTO "generated_tokens" ("name") VALUES (?) RETURNING "id"')
            ->and($token->id)->toBe($this->uuid);
    });

    it('inserts a generated key that is already set without RETURNING', function (): void {
        $connection = createReturningSpyConnection($this->sqlLog, false);
        $repository = new RepositoryTestGeneratedKeyTokenRepository(
            $connection,
            $this->metadataFactory,
            $this->hydrator,
        );
        $token = new RepositoryTestGeneratedKeyToken();
        $token->id = $this->uuid;
        $token->name = 'api';

        $repository->save($token);

        expect($this->sqlLog)->toBe([[
            'type' => 'execute',
            'sql' => 'INSERT INTO "generated_tokens" ("id", "name") VALUES (?, ?)',
            'bindings' => [$this->uuid, 'api'],
        ]])
            ->and($token->id)->toBe($this->uuid);
    });

    it('throws RepositoryException for an unset generated key on a connection without RETURNING', function (): void {
        $connection = createReturningSpyConnection($this->sqlLog, false);
        $repository = new RepositoryTestGeneratedKeyTokenRepository(
            $connection,
            $this->metadataFactory,
            $this->hydrator,
        );
        $token = new RepositoryTestGeneratedKeyToken();

        expect(fn () => $repository->save($token))
            ->toThrow(RepositoryException::class, RepositoryTestGeneratedKeyToken::class)
            ->and(fn () => $repository->save($token))
            ->toThrow(RepositoryException::class, 'cannot read a generated key back')
            ->and($this->sqlLog)->toBe([]);
    });

    it('throws RepositoryException for an unset key that is neither generated nor auto-increment', function (): void {
        $connection = createReturningSpyConnection($this->sqlLog, true);
        $repository = new RepositoryTestPlainKeyTokenRepository($connection, $this->metadataFactory, $this->hydrator);
        $token = new RepositoryTestPlainKeyToken();

        expect(fn () => $repository->save($token))
            ->toThrow(RepositoryException::class, "Primary key 'id' of entity")
            ->and($this->sqlLog)->toBe([]);
    });

    it('throws RepositoryException for a null key that is neither generated nor auto-increment', function (): void {
        $connection = createReturningSpyConnection($this->sqlLog, true);
        $repository = new RepositoryTestPlainKeyTokenRepository($connection, $this->metadataFactory, $this->hydrator);
        $token = new RepositoryTestPlainKeyToken();
        $token->id = null;

        try {
            $repository->save($token);
            $this->fail('Expected a RepositoryException for a null primary key');
        } catch (RepositoryException $e) {
            expect($e->getMessage())->toContain("Primary key 'id' of entity")
                ->and($e->getSuggestion())->toContain('generated: true')
                ->and($this->sqlLog)->toBe([]);
        }
    });

    it('treats the entity as persisted after a generated key is read back', function (): void {
        $connection = createReturningSpyConnection($this->sqlLog, true, [['id' => $this->uuid]]);
        $repository = new RepositoryTestGeneratedKeyTokenRepository(
            $connection,
            $this->metadataFactory,
            $this->hydrator,
        );
        $token = new RepositoryTestGeneratedKeyToken();
        $token->name = 'api';
        $repository->save($token);

        $token->name = 'web';
        $repository->save($token);

        expect($this->sqlLog[1])->toBe([
            'type' => 'execute',
            'sql' => 'UPDATE "generated_tokens" SET "name" = ? WHERE "id" = ?',
            'bindings' => ['web', $this->uuid],
        ]);
    });

    it('throws RepositoryException when RETURNING does not return exactly one row', function (): void {
        $connection = createReturningSpyConnection($this->sqlLog, true);
        $repository = new RepositoryTestGeneratedKeyTokenRepository(
            $connection,
            $this->metadataFactory,
            $this->hydrator,
        );

        expect(fn () => $repository->save(new RepositoryTestGeneratedKeyToken()))
            ->toThrow(RepositoryException::class, 'RETURNING');
    });
});
