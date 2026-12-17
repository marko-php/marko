<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Repository;

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\HasMany;
use Marko\Database\Attributes\HasOne;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityCollection;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadata;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Entity\RelationshipLoader;
use Marko\Database\Exceptions\InvalidColumnException;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Database\Query\QueryBuilderFactoryInterface;
use Marko\Database\Query\QueryBuilderInterface;
use Marko\Database\Query\QuerySpecification;
use Marko\Database\Query\SortDirectionConverter;
use Marko\Database\Repository\RepositoryQueryBuilder;
use SortDirection;

// ── Entity Fixtures ────────────────────────────────────────────────────────────

#[Table('rqb_users')]
class RqbUser extends Entity
{
    /** @noinspection PhpUnused */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused */
    #[Column]
    public string $name = '';

    #[HasOne(RqbProfile::class, foreignKey: 'userId')]
    public ?RqbProfile $profile = null;

    #[HasMany(RqbPost::class, foreignKey: 'userId')]
    /** @var RqbPost[] */
    public array $posts = [];
}

#[Table('rqb_profiles')]
class RqbProfile extends Entity
{
    /** @noinspection PhpUnused */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused */
    #[Column]
    public int $userId = 0;
}

#[Table('rqb_posts')]
class RqbPost extends Entity
{
    /** @noinspection PhpUnused */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused */
    #[Column]
    public int $userId = 0;

    /** @noinspection PhpUnused */
    #[Column]
    public string $title = '';
}

// ── Helpers ────────────────────────────────────────────────────────────────────

/**
 * @param array<array<string, mixed>> $rows
 */
function makeRqbStubBuilder(
    array $rows = [],
): QueryBuilderInterface {
    return new class ($rows) implements QueryBuilderInterface
    {
        /** @var array<string> */
        public array $wheresCalled = [];

        /** @var array<string> */
        public array $orderByCalled = [];

        /** @var array<array{expression: string, bindings: array<mixed>}> */
        public array $selectRawCalled = [];

        /** @var array<array{expression: string, bindings: array<mixed>}> */
        public array $whereRawCalled = [];

        /** @var array<string> */
        public array $orderByRawCalled = [];

        public bool $selectRawShouldThrow = false;

        public bool $whereRawShouldThrow = false;

        public bool $orderByRawShouldThrow = false;

        public function __construct(private readonly array $rows) {}

        public function table(
            string $table,
            ?string $alias = null,
        ): static {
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
            $this->wheresCalled[] = "$column $operator $value";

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
            $this->orderByCalled[] = $column . ' ' . SortDirectionConverter::toSql($direction);

            return $this;
        }

        public function orderByRaw(
            string $expression,
            SortDirection $direction = SortDirection::Ascending,
        ): static {
            if ($this->orderByRawShouldThrow) {
                throw InvalidColumnException::invalidColumn($expression);
            }

            $this->orderByRawCalled[] = $expression . ' ' . SortDirectionConverter::toSql($direction);

            return $this;
        }

        public function selectRaw(
            string $expression,
            array $bindings = [],
        ): static {
            if ($this->selectRawShouldThrow) {
                throw InvalidColumnException::invalidColumn($expression);
            }

            $this->selectRawCalled[] = ['expression' => $expression, 'bindings' => $bindings];

            return $this;
        }

        public function whereRaw(
            string $expression,
            array $bindings = [],
        ): static {
            if ($this->whereRawShouldThrow) {
                throw InvalidColumnException::invalidColumn($expression);
            }

            $this->whereRawCalled[] = ['expression' => $expression, 'bindings' => $bindings];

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
            return $this->rows;
        }

        public function first(): ?array
        {
            return $this->rows[0] ?? null;
        }

        public function insert(
            array $data,
            ?string $primaryKey = null,
        ): int {
            return 0;
        }

        public function update(
            array $data,
        ): int {
            return 0;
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
            return 0;
        }

        public function delete(): int
        {
            return 0;
        }

        public function count(
            ?string $column = null,
        ): int {
            return count($this->rows);
        }

        public function raw(
            string $sql,
            array $bindings = [],
        ): array {
            return [];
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

function makeRqbLoader(
    array $relatedRows = [],
): RelationshipLoader {
    $stubBuilder = makeRqbStubBuilder($relatedRows);

    $factory = new class ($stubBuilder) implements QueryBuilderFactoryInterface
    {
        public function __construct(private readonly QueryBuilderInterface $builder) {}

        public function create(): QueryBuilderInterface
        {
            return $this->builder;
        }
    };

    return new RelationshipLoader(
        new EntityMetadataFactory(),
        new EntityHydrator(),
        $factory,
    );
}

function makeRqbMetadata(): EntityMetadata
{
    return (new EntityMetadataFactory())->parse(RqbUser::class);
}

function makeRqb(
    QueryBuilderInterface $stubBuilder,
    ?RelationshipLoader $loader = null,
): RepositoryQueryBuilder {
    return new RepositoryQueryBuilder(
        queryBuilder: $stubBuilder,
        hydrator: new EntityHydrator(),
        metadata: makeRqbMetadata(),
        entityClass: RqbUser::class,
        relationshipLoader: $loader,
    );
}

// ── with() on Query Builder ─────────────────────────────────────────────────────

it('accepts relationship names via with', function (): void {
    $stub = makeRqbStubBuilder();
    $rqb = makeRqb($stub, makeRqbLoader());

    $result = $rqb->with('profile');

    expect($result)->toBeInstanceOf(RepositoryQueryBuilder::class);
});

it('loads relationships on getEntities results', function (): void {
    $rows = [['id' => 1, 'name' => 'Alice']];
    $profileRows = [['id' => 10, 'user_id' => 1]];
    $stub = makeRqbStubBuilder($rows);
    $loader = makeRqbLoader($profileRows);
    $rqb = makeRqb($stub, $loader);

    $collection = $rqb->with('profile')->getEntities();
    $entities = $collection->toArray();

    expect($entities)->toHaveCount(1)
        ->and($entities[0]->profile)->toBeInstanceOf(RqbProfile::class);
});

it('loads relationships on firstEntity result', function (): void {
    $rows = [['id' => 1, 'name' => 'Alice']];
    $profileRows = [['id' => 10, 'user_id' => 1]];
    $stub = makeRqbStubBuilder($rows);
    $loader = makeRqbLoader($profileRows);
    $rqb = makeRqb($stub, $loader);

    $entity = $rqb->with('profile')->firstEntity();

    expect($entity)->toBeInstanceOf(RqbUser::class)
        ->and($entity->profile)->toBeInstanceOf(RqbProfile::class);
});

it('returns null from firstEntity without loading when no result', function (): void {
    $stub = makeRqbStubBuilder([]);
    $loader = makeRqbLoader();
    $rqb = makeRqb($stub, $loader);

    $entity = $rqb->with('profile')->firstEntity();

    expect($entity)->toBeNull();
});

it('chains with and where clauses fluently', function (): void {
    $stub = makeRqbStubBuilder([]);
    $rqb = makeRqb($stub, makeRqbLoader());

    $result = $rqb->with('profile')->where('name', '=', 'Alice');

    expect($result)->toBeInstanceOf(RepositoryQueryBuilder::class)
        ->and($stub->wheresCalled)->toBe(['name = Alice']);
});

// ── matching() on Query Builder ─────────────────────────────────────────────────

it('applies single specification via matching', function (): void {
    $rows = [['id' => 1, 'name' => 'Alice']];
    $stub = makeRqbStubBuilder($rows);
    $rqb = makeRqb($stub);

    $activeSpec = new class () implements QuerySpecification
    {
        public function apply(
            QueryBuilderInterface $builder,
        ): void {
            $builder->where('name', '=', 'Alice');
        }
    };

    $collection = $rqb->matching($activeSpec);

    expect($collection)->toBeInstanceOf(EntityCollection::class)
        ->and($collection->count())->toBe(1)
        ->and($stub->wheresCalled)->toBe(['name = Alice']);
});

it('applies multiple specifications via matching', function (): void {
    $rows = [
        ['id' => 1, 'name' => 'Alice'],
        ['id' => 2, 'name' => 'Bob'],
    ];
    $stub = makeRqbStubBuilder($rows);
    $rqb = makeRqb($stub);

    $firstSpec = new class () implements QuerySpecification
    {
        public function apply(
            QueryBuilderInterface $builder,
        ): void {
            $builder->where('name', '!=', 'Charlie');
        }
    };

    $secondSpec = new class () implements QuerySpecification
    {
        public function apply(
            QueryBuilderInterface $builder,
        ): void {
            $builder->where('id', '>', 0);
        }
    };

    $collection = $rqb->matching($firstSpec, $secondSpec);

    expect($collection)->toBeInstanceOf(EntityCollection::class)
        ->and($collection->count())->toBe(2)
        ->and($stub->wheresCalled)->toBe(['name != Charlie', 'id > 0']);
});

it('chains matching with where and orderBy', function (): void {
    $stub = makeRqbStubBuilder([]);
    $rqb = makeRqb($stub);

    $spec = new class () implements QuerySpecification
    {
        public function apply(
            QueryBuilderInterface $builder,
        ): void {
            $builder->where('name', '=', 'Alice');
        }
    };

    $rqb->where('id', '>', 0)->orderBy('name', SortDirection::Ascending)->matching($spec);

    expect($stub->wheresCalled)->toBe(['id > 0', 'name = Alice'])
        ->and($stub->orderByCalled)->toBe(['name ASC']);
});

it('chains matching with with for relationships and specifications together', function (): void {
    $rows = [['id' => 1, 'name' => 'Alice']];
    $profileRows = [['id' => 10, 'user_id' => 1]];
    $stub = makeRqbStubBuilder($rows);
    $loader = makeRqbLoader($profileRows);
    $rqb = makeRqb($stub, $loader);

    $spec = new class () implements QuerySpecification
    {
        public function apply(
            QueryBuilderInterface $builder,
        ): void {
            $builder->where('name', '=', 'Alice');
        }
    };

    $collection = $rqb->with('profile')->matching($spec);

    expect($collection)->toBeInstanceOf(EntityCollection::class)
        ->and($collection->count())->toBe(1)
        ->and($collection->toArray()[0]->profile)->toBeInstanceOf(RqbProfile::class);
});

// ── getEntities Return Type ─────────────────────────────────────────────────────

it('returns EntityCollection from getEntities', function (): void {
    $rows = [
        ['id' => 1, 'name' => 'Alice'],
        ['id' => 2, 'name' => 'Bob'],
    ];
    $stub = makeRqbStubBuilder($rows);
    $rqb = makeRqb($stub);

    $result = $rqb->getEntities();

    expect($result)->toBeInstanceOf(EntityCollection::class)
        ->and($result->count())->toBe(2);
});

it('returns empty EntityCollection when no results', function (): void {
    $stub = makeRqbStubBuilder([]);
    $rqb = makeRqb($stub);

    $result = $rqb->getEntities();

    expect($result)->toBeInstanceOf(EntityCollection::class)
        ->and($result->isEmpty())->toBeTrue();
});

// ── selectRaw / whereRaw delegation ───────────────────────────────────────────

it('selectRaw delegates to the inner query builder with the same expression and bindings', function (): void {
    $stub = makeRqbStubBuilder();
    $rqb = makeRqb($stub);

    $rqb->selectRaw('COALESCE(a, b) AS resolved', [1, 2]);

    expect($stub->selectRawCalled)->toBe([
        ['expression' => 'COALESCE(a, b) AS resolved', 'bindings' => [1, 2]],
    ]);
});

it('selectRaw returns the wrapper for fluent chaining', function (): void {
    $stub = makeRqbStubBuilder();
    $rqb = makeRqb($stub);

    $result = $rqb->selectRaw('COUNT(*) AS total');

    expect($result)->toBeInstanceOf(RepositoryQueryBuilder::class);
});

it('selectRaw propagates InvalidColumnException from the inner builder', function (): void {
    $stub = makeRqbStubBuilder();
    $stub->selectRawShouldThrow = true;
    $rqb = makeRqb($stub);

    expect(fn () => $rqb->selectRaw('bad;expression'))->toThrow(InvalidColumnException::class);
});

it('whereRaw delegates to the inner query builder with the same expression and bindings', function (): void {
    $stub = makeRqbStubBuilder();
    $rqb = makeRqb($stub);

    $rqb->whereRaw('COALESCE(price, base) > ?', [100]);

    expect($stub->whereRawCalled)->toBe([
        ['expression' => 'COALESCE(price, base) > ?', 'bindings' => [100]],
    ]);
});

it('whereRaw returns the wrapper for fluent chaining', function (): void {
    $stub = makeRqbStubBuilder();
    $rqb = makeRqb($stub);

    $result = $rqb->whereRaw('status = ?', ['active']);

    expect($result)->toBeInstanceOf(RepositoryQueryBuilder::class);
});

it('whereRaw propagates InvalidColumnException from the inner builder', function (): void {
    $stub = makeRqbStubBuilder();
    $stub->whereRawShouldThrow = true;
    $rqb = makeRqb($stub);

    expect(fn () => $rqb->whereRaw('bad;expression'))->toThrow(InvalidColumnException::class);
});

it('orderByRaw delegates to the inner query builder with the same expression and direction', function (): void {
    $stub = makeRqbStubBuilder();
    $rqb = makeRqb($stub);

    $rqb->orderByRaw('LENGTH(name)', SortDirection::Descending);

    expect($stub->orderByRawCalled)->toBe(['LENGTH(name) DESC']);
});

it('orderByRaw returns the wrapper for fluent chaining', function (): void {
    $stub = makeRqbStubBuilder();
    $rqb = makeRqb($stub);

    $result = $rqb->orderByRaw('LENGTH(name)');

    expect($result)->toBeInstanceOf(RepositoryQueryBuilder::class);
});

it('orderByRaw propagates InvalidColumnException from the inner builder', function (): void {
    $stub = makeRqbStubBuilder();
    $stub->orderByRawShouldThrow = true;
    $rqb = makeRqb($stub);

    expect(fn () => $rqb->orderByRaw('bad;expression'))->toThrow(InvalidColumnException::class);
});

it(
    'the wrapper can chain selectRaw and whereRaw alongside the existing methods (e.g. select.selectRaw.where.whereRaw.orderBy)',
    function (): void {
        $stub = makeRqbStubBuilder([]);
        $rqb = makeRqb($stub);

        $result = $rqb
            ->select('id', 'name')
            ->selectRaw('COALESCE(a, b) AS resolved', [1])
            ->where('status', '=', 'active')
            ->whereRaw('score > ?', [50])
            ->orderBy('name', SortDirection::Ascending);

        expect($result)->toBeInstanceOf(RepositoryQueryBuilder::class)
            ->and($stub->selectRawCalled)->toBe([
                ['expression' => 'COALESCE(a, b) AS resolved', 'bindings' => [1]],
            ])
            ->and($stub->wheresCalled)->toBe(['status = active'])
            ->and($stub->whereRawCalled)->toBe([
                ['expression' => 'score > ?', 'bindings' => [50]],
            ])
            ->and($stub->orderByCalled)->toBe(['name ASC']);
    },
);

it(
    'a QuerySpecification that calls $builder->selectRaw(...) inside its apply() method works correctly when invoked via matching()',
    function (): void {
        $rows = [['id' => 1, 'name' => 'Alice']];
        $stub = makeRqbStubBuilder($rows);
        $rqb = makeRqb($stub);

        $spec = new class () implements QuerySpecification
        {
            public function apply(
                QueryBuilderInterface $builder,
            ): void {
                $builder->selectRaw('COALESCE(a, b) AS resolved', [42]);
            }
        };

        $collection = $rqb->matching($spec);

        expect($collection)->toBeInstanceOf(EntityCollection::class)
            ->and($stub->selectRawCalled)->toBe([
                ['expression' => 'COALESCE(a, b) AS resolved', 'bindings' => [42]],
            ]);
    },
);

it(
    'a QuerySpecification that calls $builder->whereRaw(...) inside its apply() method works correctly when invoked via matching()',
    function (): void {
        $rows = [['id' => 1, 'name' => 'Alice']];
        $stub = makeRqbStubBuilder($rows);
        $rqb = makeRqb($stub);

        $spec = new class () implements QuerySpecification
        {
            public function apply(
                QueryBuilderInterface $builder,
            ): void {
                $builder->whereRaw('score > ?', [50]);
            }
        };

        $collection = $rqb->matching($spec);

        expect($collection)->toBeInstanceOf(EntityCollection::class)
            ->and($stub->whereRawCalled)->toBe([
                ['expression' => 'score > ?', 'bindings' => [50]],
            ]);
    },
);

// ── Row locks and upsert ────────────────────────────────────────────────────────

it('delegates lock methods from RepositoryQueryBuilder and returns itself', function (string $method): void {
    $inner = $this->createMock(QueryBuilderInterface::class);
    $inner->expects($this->once())->method($method)->willReturnSelf();
    $rqb = makeRqb($inner);

    expect($rqb->{$method}())->toBe($rqb);
})->with(['lockForUpdate', 'sharedLock', 'skipLocked', 'noWait']);

it('delegates upsert from RepositoryQueryBuilder', function (): void {
    $rows = [['email' => 'ada@example.com', 'name' => 'Ada']];
    $inner = $this->createMock(QueryBuilderInterface::class);
    $inner->expects($this->once())
        ->method('upsert')
        ->with($rows, ['email'], ['name'])
        ->willReturn(1);
    $rqb = makeRqb($inner);

    expect($rqb->upsert($rows, ['email'], ['name']))->toBe(1);
});

it('delegates whereNotIn, whereColumn, whereExists and whereNotExists to the inner builder', function (): void {
    $subquery = $this->createStub(QueryBuilderInterface::class);
    $inner = $this->createMock(QueryBuilderInterface::class);
    $inner->expects($this->once())->method('whereNotIn')->with('status', ['a'])->willReturnSelf();
    $inner->expects($this->once())->method('whereColumn')->with('a', '=', 'b')->willReturnSelf();
    $inner->expects($this->once())->method('whereExists')->with($subquery)->willReturnSelf();
    $inner->expects($this->once())->method('whereNotExists')->with($subquery)->willReturnSelf();
    $rqb = makeRqb($inner);

    expect($rqb->whereNotIn('status', ['a'])->whereColumn('a', '=', 'b')->whereExists($subquery)
        ->whereNotExists($subquery))->toBe($rqb);
});

it('passes a table alias through to the inner builder', function (): void {
    $inner = $this->createMock(QueryBuilderInterface::class);
    $inner->expects($this->once())->method('table')->with('rqb_users', 'u')->willReturnSelf();

    expect(makeRqb($inner)->table('rqb_users', 'u'))->toBeInstanceOf(RepositoryQueryBuilder::class);
});

it('throws when whereHas is called without a RelationshipExistsCompiler', function (): void {
    $rqb = makeRqb(makeRqbStubBuilder());

    expect(fn () => $rqb->whereHas('posts'))
        ->toThrow(RepositoryException::class, 'has no RelationshipExistsCompiler configured')
        ->and(fn () => $rqb->whereDoesntHave('posts'))
        ->toThrow(RepositoryException::class, 'has no RelationshipExistsCompiler configured');
});

it('lists the available relationships when with() names an unknown one', function (): void {
    expect(fn () => makeRqb(makeRqbStubBuilder(), makeRqbLoader())->with('comments'))->toThrow(
        RepositoryException::class,
        "Entity '" . RqbUser::class . "' does not have a relationship named 'comments'. "
        . 'Available relationships: profile, posts.',
    );
});

it('throws when with is called on a query builder without a relationship loader', function (): void {
    expect(fn () => makeRqb(makeRqbStubBuilder())->with('profile'))->toThrow(
        RepositoryException::class,
        'No RelationshipLoader is configured for',
    );
});
