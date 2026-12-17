<?php

declare(strict_types=1);

use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Exceptions\InvalidColumnException;
use Marko\Database\Query\QueryBuilderFactoryInterface;
use Marko\Database\Query\QueryBuilderInterface;
use Marko\Database\Query\Sql;
use Marko\Database\Tests\Query\BracketDialectQueryBuilder;
use Marko\Database\Tests\Query\RecordingQueryConnection;

enum ExpressionStatus: string
{
    case Running = 'running';
}

function expressionBuilder(
    RecordingQueryConnection $connection,
    ?DatabaseTimezoneConfig $databaseTimezoneConfig = null,
): BracketDialectQueryBuilder {
    $factory = new readonly class ($connection, $databaseTimezoneConfig) implements QueryBuilderFactoryInterface
    {
        public function __construct(
            private ConnectionInterface $connection,
            private ?DatabaseTimezoneConfig $databaseTimezoneConfig,
        ) {}

        public function create(): QueryBuilderInterface
        {
            return new BracketDialectQueryBuilder($this->connection, $this, $this->databaseTimezoneConfig);
        }
    };

    return new BracketDialectQueryBuilder($connection, $factory, $databaseTimezoneConfig);
}

describe('SqlQueryBuilder expressions', function (): void {
    it('compiles an expression in update() and keeps the bindings in order', function (): void {
        $connection = new RecordingQueryConnection();

        expressionBuilder($connection)
            ->table('jobs')
            ->where('id', '=', 7)
            ->update([
                'status' => 'running',
                'started_at' => Sql::expr('COALESCE(started_at, ?)', ['2026-03-01']),
                'attempts' => 3,
            ]);

        expect($connection->lastExecuteSql)
            ->toBe(
                'UPDATE [jobs] SET [status] = ?, [started_at] = COALESCE(started_at, ?), [attempts] = ? WHERE [id] = ?',
            )
            ->and($connection->lastExecuteBindings)->toBe(['running', '2026-03-01', 3, 7]);
    });

    it('converts dates and enums in expression bindings', function (): void {
        $connection = new RecordingQueryConnection();
        $date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('UTC'));

        expressionBuilder($connection, DatabaseTimezoneConfig::fromName('Asia/Tokyo'))
            ->table('jobs')
            ->update([
                'started_at' => Sql::expr('COALESCE(started_at, ?)', [$date]),
                'state' => Sql::expr('?', [ExpressionStatus::Running]),
            ]);

        expect($connection->lastExecuteBindings)->toBe(['2026-03-01 21:00:00', 'running']);
    });

    it('rejects a dangerous pattern in an update expression', function (): void {
        $connection = new RecordingQueryConnection();

        expect(fn () => expressionBuilder($connection)
            ->table('jobs')
            ->update(['attempts' => Sql::expr('attempts + 1; DROP TABLE jobs')]))
            ->toThrow(InvalidColumnException::class)
            ->and($connection->lastExecuteSql)->toBe('');
    });

    it('increments a column by one or by the given amount, negative included', function (): void {
        $connection = new RecordingQueryConnection();
        $builder = fn (): BracketDialectQueryBuilder => expressionBuilder($connection)
            ->table('jobs')
            ->where('id', '=', 7);

        $affected = $builder()->increment('attempts');
        $byOne = [$connection->lastExecuteSql, $connection->lastExecuteBindings];

        $builder()->increment('attempts', -2);
        $negative = $connection->lastExecuteBindings;

        $builder()->increment('price', 0.1);
        $fraction = $connection->lastExecuteBindings;

        expect($affected)->toBe(1)
            ->and($byOne)->toBe(['UPDATE [jobs] SET [attempts] = [attempts] + ? WHERE [id] = ?', [1, 7]])
            ->and($negative)->toBe([-2, 7])
            ->and($fraction)->toBe([0.1, 7]);
    });

    it('binds a plain string in update() as a value, never as an expression', function (): void {
        $connection = new RecordingQueryConnection();

        expressionBuilder($connection)
            ->table('jobs')
            ->update(['attempts' => 'attempts + 1']);

        expect($connection->lastExecuteSql)->toBe('UPDATE [jobs] SET [attempts] = ?')
            ->and($connection->lastExecuteBindings)->toBe(['attempts + 1']);
    });
});

describe('SqlQueryBuilder updateReturning()', function (): void {
    it('compiles the update with its RETURNING columns and returns the rows', function (): void {
        $connection = new RecordingQueryConnection(rows: [['id' => 7, 'attempts' => 4]]);

        $rows = expressionBuilder($connection)
            ->table('jobs')
            ->where('id', '=', 7)
            ->updateReturning(
                ['status' => 'running', 'attempts' => Sql::expr('attempts + ?', [1])],
                ['id', 'attempts'],
            );

        expect($connection->lastQuerySql)
            ->toBe(
                'UPDATE [jobs] SET [status] = ?, [attempts] = attempts + ? WHERE [id] = ? RETURNING [id], [attempts]',
            )
            ->and($connection->lastQueryBindings)->toBe(['running', 1, 7])
            ->and($rows)->toBe([['id' => 7, 'attempts' => 4]]);
    });

    it('returns every column for a star', function (): void {
        $connection = new RecordingQueryConnection();

        expressionBuilder($connection)
            ->table('jobs')
            ->updateReturning(['status' => 'running'], ['*']);

        expect($connection->lastQuerySql)->toBe('UPDATE [jobs] SET [status] = ? RETURNING *');
    });

    it('throws without columns and for an invalid column name', function (): void {
        $connection = new RecordingQueryConnection();
        $update = fn (array $columns): array => expressionBuilder($connection)
            ->table('jobs')
            ->updateReturning(['status' => 'running'], $columns);

        expect(fn () => $update([]))
            ->toThrow(InvalidColumnException::class, 'at least one column')
            ->and(fn () => $update(['id; DROP TABLE jobs']))
            ->toThrow(InvalidColumnException::class, 'id; DROP TABLE jobs')
            ->and($connection->lastQuerySql)->toBe('');
    });
});
