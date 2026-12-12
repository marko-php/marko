<?php

declare(strict_types=1);

use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Exceptions\InvalidAggregateException;
use Marko\Database\Exceptions\LockException;
use Marko\Database\Query\QueryBuilderFactoryInterface;
use Marko\Database\Query\QueryBuilderInterface;
use Marko\Database\Tests\Query\BracketDialectQueryBuilder;
use Marko\Database\Tests\Query\RecordingQueryConnection;

function bracketBuilder(
    RecordingQueryConnection $connection,
): BracketDialectQueryBuilder {
    $factory = new readonly class ($connection) implements QueryBuilderFactoryInterface
    {
        public function __construct(
            private ConnectionInterface $connection,
        ) {}

        public function create(): QueryBuilderInterface
        {
            return new BracketDialectQueryBuilder($this->connection, $this);
        }
    };

    return new BracketDialectQueryBuilder($connection, $factory);
}

function aggregateGuardBuilder(
    RecordingQueryConnection $connection,
    string $part,
): BracketDialectQueryBuilder {
    $builder = bracketBuilder($connection)->table('posts');

    return match ($part) {
        'distinct' => $builder->distinct(),
        'groupBy' => $builder->groupBy('tenant_id'),
        'having' => $builder->having('COUNT(*) > ?', [1]),
        'limit' => $builder->limit(10),
        'offset' => $builder->offset(0),
        'union' => $builder->union(bracketBuilder($connection)->table('posts')),
        'unionAll' => $builder->unionAll(bracketBuilder($connection)->table('posts')),
    };
}

describe('SqlQueryBuilder', function (): void {
    it('compiles every select clause in the shared base through a test dialect', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)
            ->table('users')
            ->select('users.name', 'COUNT(*) AS total')
            ->join('posts', 'users.id', '=', 'posts.user_id')
            ->where('status', '=', 'active')
            ->groupBy('users.name')
            ->having('total > ?', [1])
            ->orderBy('users.name', SortDirection::Descending)
            ->limit(10)
            ->offset(5)
            ->get();

        expect($connection->lastQuerySql)->toBe(
            'SELECT [users.name], COUNT(*) AS [total] FROM [users]'
            . ' INNER JOIN [posts] ON [users.id] = [posts.user_id]'
            . ' WHERE [status] = ? GROUP BY [users.name] HAVING total > ?'
            . ' ORDER BY [users.name] DESC LIMIT 10 OFFSET 5',
        )->and($connection->lastQueryBindings)->toBe(['active', 1]);
    });

    it(
        'rejects a string sort direction in orderBy with a TypeError instead of falling back to ASC',
        function (): void {
            $connection = new RecordingQueryConnection();

            expect(fn () => bracketBuilder($connection)->table('users')->orderBy('name', 'descending'))
                ->toThrow(TypeError::class);
        },
    );

    it('rejects a string sort direction in orderByRaw with a TypeError', function (): void {
        $connection = new RecordingQueryConnection();

        expect(fn () => bracketBuilder($connection)->table('users')->orderByRaw('LENGTH(name)', 'DESC'))
            ->toThrow(TypeError::class);
    });

    it('delegates identifier quoting to the dialect hook', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)->table('users')->where('email', '=', 'a@b.c')->delete();

        expect($connection->lastExecuteSql)->toBe('DELETE FROM [users] WHERE [email] = ?');
    });

    it('delegates json path compilation to the dialect hook', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)
            ->table('users')
            ->where('data->>city', '=', 'Paris')
            ->whereJsonContains('data->tags', ['a'])
            ->whereJsonExists('data->profile->age')
            ->get();

        expect($connection->lastQuerySql)->toBe(
            'SELECT * FROM [users] WHERE JSON_AT([data], city) = ?'
            . ' AND CONTAINS(JSON_AT([data], tags), ?) AND HAS_PATH(JSON_AT([data], profile.age))',
        );
    });

    it('delegates the upsert conflict clause to the dialect hook', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)
            ->table('users')
            ->upsert([['email' => 'a@b.c', 'name' => 'A']], ['email'], ['name']);

        expect($connection->lastExecuteSql)->toBe(
            'INSERT INTO [users] ([email], [name]) VALUES (?, ?) CONFLICT([email]) SET [name]',
        );
    });

    it('validates lock modifiers in the base before asking the dialect for the lock clause', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)->table('users')->lockForUpdate()->skipLocked()->get();

        expect($connection->lastQuerySql)->toBe('SELECT * FROM [users] LOCK_UPDATE SKIP LOCKED')
            ->and(fn () => bracketBuilder($connection)->table('users')->lockForUpdate()->skipLocked()->noWait()->get())
            ->toThrow(LockException::class)
            ->and(fn () => bracketBuilder($connection)->table('users')->skipLocked()->get())
            ->toThrow(LockException::class)
            ->and(
                fn () => bracketBuilder(new RecordingQueryConnection(open: false))->table(
                    'users',
                )->sharedLock()->get(),
            )
            ->toThrow(LockException::class)
            ->and(fn () => bracketBuilder($connection)->table('users')->sharedLock()->count())
            ->toThrow(LockException::class);
    });

    it('returns the key from the dialect insert hook', function (): void {
        $connection = new RecordingQueryConnection();

        $id = bracketBuilder($connection)->table('users')->insert(['name' => 'A']);

        expect($id)->toBe(7)
            ->and($connection->lastExecuteSql)->toBe('INSERT INTO [users] ([name]) VALUES (?)');
    });

    it('wraps the where group in parentheses when an orWhere is followed by a whereIn', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)
            ->table('posts')
            ->where('status', '=', 'draft')
            ->orWhere('owner_id', '=', 5)
            ->whereIn('tenant_id', [1, 2])
            ->get();

        expect($connection->lastQuerySql)->toBe(
            'SELECT * FROM [posts] WHERE ([status] = ? OR [owner_id] = ?) AND [tenant_id] IN (?, ?)',
        )->and($connection->lastQueryBindings)->toBe(['draft', 5, 1, 2]);
    });

    it(
        'wraps the where group in parentheses when an orWhere is combined with other condition types',
        function (): void {
            $connection = new RecordingQueryConnection();
            $builder = fn (): QueryBuilderInterface => bracketBuilder($connection)
                ->table('posts')
                ->where('status', '=', 'draft')
                ->orWhere('owner_id', '=', 5);

            $builder()->whereNull('deleted_at')->get();
            $nullSql = $connection->lastQuerySql;
            $builder()->whereNotNull('published_at')->get();
            $notNullSql = $connection->lastQuerySql;
            $builder()->whereColumn('posts.author_id', '=', 'users.id')->get();
            $columnSql = $connection->lastQuerySql;
            $builder()->whereExists(fn (QueryBuilderInterface $sub) => $sub->table('users')->whereRaw('1 = 1'))->get();
            $existsSql = $connection->lastQuerySql;
            $builder()->whereRaw('tenant_id = ?', [9])->get();
            $rawSql = $connection->lastQuerySql;

            expect($nullSql)->toBe(
                'SELECT * FROM [posts] WHERE ([status] = ? OR [owner_id] = ?) AND [deleted_at] IS NULL',
            )
                ->and($notNullSql)->toBe(
                    'SELECT * FROM [posts] WHERE ([status] = ? OR [owner_id] = ?) AND [published_at] IS NOT NULL',
                )
                ->and($columnSql)->toBe(
                    'SELECT * FROM [posts] WHERE ([status] = ? OR [owner_id] = ?) AND [posts.author_id] = [users.id]',
                )
                ->and($existsSql)->toBe(
                    'SELECT * FROM [posts] WHERE ([status] = ? OR [owner_id] = ?) AND EXISTS (SELECT * FROM [users] WHERE 1 = 1)',
                )
                ->and($rawSql)->toBe(
                    'SELECT * FROM [posts] WHERE ([status] = ? OR [owner_id] = ?) AND (tenant_id = ?)',
                );
        },
    );

    it('wraps the where group on update, delete and count too', function (): void {
        $connection = new RecordingQueryConnection();
        $builder = fn (): QueryBuilderInterface => bracketBuilder($connection)
            ->table('posts')
            ->where('status', '=', 'draft')
            ->orWhere('owner_id', '=', 5)
            ->whereIn('tenant_id', [1]);

        $builder()->update(['title' => 'x']);
        $updateSql = $connection->lastExecuteSql;
        $builder()->delete();
        $deleteSql = $connection->lastExecuteSql;
        $builder()->count();
        $countSql = $connection->lastQuerySql;

        expect($updateSql)->toContain('WHERE ([status] = ? OR [owner_id] = ?) AND [tenant_id] IN (?)')
            ->and($deleteSql)->toContain('WHERE ([status] = ? OR [owner_id] = ?) AND [tenant_id] IN (?)')
            ->and($countSql)->toContain('WHERE ([status] = ? OR [owner_id] = ?) AND [tenant_id] IN (?)');
    });

    it('leaves the SQL unchanged when no orWhere is present', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)
            ->table('posts')
            ->where('status', '=', 'draft')
            ->where('owner_id', '=', 5)
            ->whereIn('tenant_id', [1, 2])
            ->get();

        expect($connection->lastQuerySql)->toBe(
            'SELECT * FROM [posts] WHERE [status] = ? AND [owner_id] = ? AND [tenant_id] IN (?, ?)',
        );
    });

    it('leaves the SQL unchanged when only where and orWhere conditions are present', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)
            ->table('posts')
            ->where('status', '=', 'draft')
            ->orWhere('owner_id', '=', 5)
            ->get();

        expect($connection->lastQuerySql)->toBe('SELECT * FROM [posts] WHERE [status] = ? OR [owner_id] = ?');
    });

    it('keeps a whereRaw expression containing OR inside the other where conditions', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)
            ->table('posts')
            ->where('tenant_id', '=', 1)
            ->whereRaw('title = ? OR title = ?', ['one', 'other tenant'])
            ->get();

        expect($connection->lastQuerySql)->toBe(
            'SELECT * FROM [posts] WHERE [tenant_id] = ? AND (title = ? OR title = ?)',
        )->and($connection->lastQueryBindings)->toBe([1, 'one', 'other tenant']);
    });

    it('keeps two whereRaw expressions apart when the first contains OR', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)
            ->table('posts')
            ->whereRaw('title = ? OR title = ?', ['other tenant', 'one'])
            ->whereRaw('tenant_id = ?', [1])
            ->get();

        expect($connection->lastQuerySql)->toBe(
            'SELECT * FROM [posts] WHERE (title = ? OR title = ?) AND (tenant_id = ?)',
        )->and($connection->lastQueryBindings)->toBe(['other tenant', 'one', 1]);
    });

    it('keeps two whereRaw expressions apart when the second contains OR', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)
            ->table('posts')
            ->whereRaw('tenant_id = ?', [1])
            ->whereRaw('title = ? OR title = ?', ['one', 'other tenant'])
            ->get();

        expect($connection->lastQuerySql)->toBe(
            'SELECT * FROM [posts] WHERE (tenant_id = ?) AND (title = ? OR title = ?)',
        )->and($connection->lastQueryBindings)->toBe([1, 'one', 'other tenant']);
    });

    it('leaves a whereRaw expression that is the only condition as written', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)
            ->table('posts')
            ->whereRaw('title = ? OR title = ?', ['one', 'two'])
            ->get();

        expect($connection->lastQuerySql)->toBe('SELECT * FROM [posts] WHERE title = ? OR title = ?')
            ->and($connection->lastQueryBindings)->toBe(['one', 'two']);
    });

    it('groups a whereRaw expression containing OR in update and delete', function (): void {
        $connection = new RecordingQueryConnection();
        $builder = fn (): QueryBuilderInterface => bracketBuilder($connection)
            ->table('posts')
            ->where('tenant_id', '=', 1)
            ->whereRaw('title = ? OR title = ?', ['one', 'other tenant']);

        $builder()->update(['title' => 'changed']);
        $updateSql = $connection->lastExecuteSql;
        $updateBindings = $connection->lastExecuteBindings;
        $builder()->delete();

        expect($updateSql)->toContain('WHERE [tenant_id] = ? AND (title = ? OR title = ?)')
            ->and($updateBindings)->toBe(['changed', 1, 'one', 'other tenant'])
            ->and($connection->lastExecuteSql)->toBe(
                'DELETE FROM [posts] WHERE [tenant_id] = ? AND (title = ? OR title = ?)',
            )
            ->and($connection->lastExecuteBindings)->toBe([1, 'one', 'other tenant']);
    });

    it('groups a whereRaw expression containing OR in an aggregate', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)
            ->table('posts')
            ->where('tenant_id', '=', 1)
            ->whereRaw('title = ? OR title = ?', ['one', 'other tenant'])
            ->count();

        expect($connection->lastQuerySql)->toBe(
            'SELECT COUNT(*) as aggregate FROM [posts] WHERE [tenant_id] = ? AND (title = ? OR title = ?)',
        )->and($connection->lastQueryBindings)->toBe([1, 'one', 'other tenant']);
    });

    it('keeps a whereRaw OR inside a whereExists subquery from escaping the correlation', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)
            ->table('posts')
            ->whereExists(
                fn (QueryBuilderInterface $query) => $query
                    ->table('posts', 'p')
                    ->whereColumn('p.user_id', '=', 'posts.user_id')
                    ->whereRaw('p.title = ? OR p.title = ?', ['one', 'one']),
            )
            ->get();

        expect($connection->lastQuerySql)->toBe(
            'SELECT * FROM [posts] WHERE EXISTS (SELECT * FROM [posts] AS [p]'
            . ' WHERE [p.user_id] = [posts.user_id] AND (p.title = ? OR p.title = ?))',
        )->and($connection->lastQueryBindings)->toBe(['one', 'one']);
    });

    it('combines two having calls with AND and keeps their bindings in order', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)
            ->table('posts')
            ->select('tenant_id')
            ->where('status', '=', 'active')
            ->groupBy('tenant_id')
            ->having('COUNT(*) > ? OR MAX(id) > ?', [1, 5])
            ->having('tenant_id > ?', [0])
            ->get();

        expect($connection->lastQuerySql)->toBe(
            'SELECT [tenant_id] FROM [posts] WHERE [status] = ? GROUP BY [tenant_id]'
            . ' HAVING (COUNT(*) > ? OR MAX(id) > ?) AND (tenant_id > ?)',
        )->and($connection->lastQueryBindings)->toBe(['active', 1, 5, 0]);
    });

    it('leaves a single having expression as written', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)
            ->table('posts')
            ->select('tenant_id')
            ->groupBy('tenant_id')
            ->having('COUNT(*) > ? OR MAX(id) > ?', [1, 5])
            ->get();

        expect($connection->lastQuerySql)->toBe(
            'SELECT [tenant_id] FROM [posts] GROUP BY [tenant_id] HAVING COUNT(*) > ? OR MAX(id) > ?',
        )->and($connection->lastQueryBindings)->toBe([1, 5]);
    });

    it('filters an aggregate on a column of a joined table', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)
            ->table('users')
            ->join('posts', 'posts.user_id', '=', 'users.id')
            ->where('posts.title', '=', 'one')
            ->count();

        expect($connection->lastQuerySql)->toBe(
            'SELECT COUNT(*) as aggregate FROM [users] INNER JOIN [posts] ON [posts.user_id] = [users.id] WHERE [posts.title] = ?',
        )->and($connection->lastQueryBindings)->toBe(['one']);
    });

    it('can count on a builder after first has been called', function (): void {
        $connection = new RecordingQueryConnection();
        $builder = bracketBuilder($connection)->table('posts');

        $builder->first();
        $builder->count();

        expect($connection->lastQuerySql)->toBe('SELECT COUNT(*) as aggregate FROM [posts]');
    });

    it('ignores orderBy and select in an aggregate', function (): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)
            ->table('users')
            ->select('name')
            ->selectRaw('? AS extra', [1])
            ->orderBy('name')
            ->where('status', '=', 'active')
            ->count();

        expect($connection->lastQuerySql)->toBe('SELECT COUNT(*) as aggregate FROM [users] WHERE [status] = ?')
            ->and($connection->lastQueryBindings)->toBe(['active']);
    });

    it('accepts a qualified column in sum, avg, min and max', function (string $method, string $function): void {
        $connection = new RecordingQueryConnection();

        bracketBuilder($connection)->table('posts')->$method('posts.user_id');

        expect($connection->lastQuerySql)->toBe("SELECT $function([posts.user_id]) as aggregate FROM [posts]");
    })->with([
        'sum' => ['sum', 'SUM'],
        'avg' => ['avg', 'AVG'],
        'min' => ['min', 'MIN'],
        'max' => ['max', 'MAX'],
    ]);

    it('still returns int or float from min and max on a numeric column', function (): void {
        $decimal = bracketBuilder(new RecordingQueryConnection(rows: [['aggregate' => '10.50']]))->table('posts');
        $integer = bracketBuilder(new RecordingQueryConnection(rows: [['aggregate' => '7']]))->table('posts');

        expect($decimal->max('price'))
            ->toBe(10.5)
            ->and($integer->min('id'))->toBe(7);
    });

    it('keeps the limit set before first for later calls', function (): void {
        $connection = new RecordingQueryConnection();
        $builder = bracketBuilder($connection)->table('posts')->limit(5);

        $builder->first();
        $firstSql = $connection->lastQuerySql;
        $builder->get();

        expect($firstSql)->toBe('SELECT * FROM [posts] LIMIT 1')
            ->and($connection->lastQuerySql)->toBe('SELECT * FROM [posts] LIMIT 5');
    });

    it(
        'throws when an aggregate is combined with distinct, groupBy, having, limit, offset or a union',
        function (string $aggregate, string $part, string $clause): void {
            $connection = new RecordingQueryConnection();
            $builder = aggregateGuardBuilder($connection, $part);

            expect(fn () => $builder->$aggregate('id'))
                ->toThrow(InvalidAggregateException::class, "$aggregate() cannot be combined with $clause")
                ->and($connection->lastQuerySql)->toBe('');
        },
    )->with([
        'count',
        'min',
        'max',
        'sum',
        'avg',
    ])->with([
        'distinct' => ['distinct', 'distinct()'],
        'groupBy' => ['groupBy', 'groupBy()'],
        'having' => ['having', 'having()'],
        'limit' => ['limit', 'limit()'],
        'offset' => ['offset', 'offset()'],
        'union' => ['union', 'union()'],
        'unionAll' => ['unionAll', 'unionAll()'],
    ]);
});
