<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Integration;

use Marko\Core\Container\Container;
use Marko\Database\PgSql\Connection\PgSqlConnection;
use Marko\Database\PgSql\Query\PgSqlQueryBuilderFactory;
use Marko\Database\PgSql\Tests\Fixtures\IntegrationDatabase;
use Marko\Database\Query\QueryBuilderInterface;

/*
 * min(), max(), sum(), avg() and count() against a real PostgreSQL server:
 * decimals come back as strings and must become floats, integers must stay
 * integers, dates and text must stay strings, and joins are counted. Uses the
 * MARKO_TEST_PGSQL_* variables and skips when they are unset (fails with
 * MARKO_INTEGRATION_REQUIRED set). Creates and drops the agg_* tables. Part of
 * the integration-services group.
 */

const PGSQL_AGGREGATE_TABLES = [
    'agg_posts',
    'agg_users',
];

function pgsqlAggregateQuery(
    PgSqlConnection $connection,
    string $table,
): QueryBuilderInterface {
    return (new PgSqlQueryBuilderFactory($connection, new Container()))->create()->table($table);
}

pest()->group('integration-services');

beforeEach(function (): void {
    $config = IntegrationDatabase::config();

    if ($config === null) {
        $this->markTestSkipped(IntegrationDatabase::SKIP_REASON);
    }

    $this->connection = new PgSqlConnection($config);

    foreach (PGSQL_AGGREGATE_TABLES as $table) {
        $this->connection->execute("DROP TABLE IF EXISTS $table");
    }

    $this->connection->execute('CREATE TABLE agg_users (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL)');
    $this->connection->execute(
        'CREATE TABLE agg_posts (id INT PRIMARY KEY, user_id INT NOT NULL, title VARCHAR(50) NOT NULL, '
        . 'published_on DATE NOT NULL, price DECIMAL(10, 2) NOT NULL)',
    );

    $this->connection->execute("INSERT INTO agg_users VALUES (1, 'Ann'), (2, 'Ben')");
    $this->connection->execute(
        "INSERT INTO agg_posts VALUES (1, 1, 'one', '2026-01-02', 10.50), (2, 1, 'two', '2025-01-01', 2.25), "
        . "(3, 2, 'three', '2025-06-01', 3.25)",
    );
});

afterEach(function (): void {
    if (isset($this->connection)) {
        foreach (PGSQL_AGGREGATE_TABLES as $table) {
            $this->connection->execute("DROP TABLE IF EXISTS $table");
        }

        $this->connection->disconnect();
    }
});

describe('PostgreSQL aggregates', function (): void {
    it('returns floats from min, max, sum and avg on a decimal column', function (): void {
        expect(pgsqlAggregateQuery($this->connection, 'agg_posts')->max('price'))->toBe(10.5)
            ->and(pgsqlAggregateQuery($this->connection, 'agg_posts')->min('price'))->toBe(2.25)
            ->and(pgsqlAggregateQuery($this->connection, 'agg_posts')->sum('price'))->toBe(16.0)
            ->and(pgsqlAggregateQuery($this->connection, 'agg_posts')->avg('price'))
            ->toBeFloat()
            ->toEqualWithDelta(5.3333, 0.001);
    });

    it('returns ints from min, max and sum on an integer column', function (): void {
        expect(pgsqlAggregateQuery($this->connection, 'agg_posts')->min('id'))->toBe(1)
            ->and(pgsqlAggregateQuery($this->connection, 'agg_posts')->max('id'))->toBe(3)
            ->and(pgsqlAggregateQuery($this->connection, 'agg_posts')->sum('id'))->toBe(6);
    });

    it('returns date and text strings from min and max', function (): void {
        expect(pgsqlAggregateQuery($this->connection, 'agg_posts')->max('published_on'))->toBe('2026-01-02')
            ->and(pgsqlAggregateQuery($this->connection, 'agg_posts')->min('published_on'))->toBe('2025-01-01')
            ->and(pgsqlAggregateQuery($this->connection, 'agg_posts')->max('title'))->toBe('two')
            ->and(pgsqlAggregateQuery($this->connection, 'agg_posts')->min('title'))->toBe('one');
    });

    it('counts the joined rows when the query has a join', function (): void {
        $joined = fn (): QueryBuilderInterface => pgsqlAggregateQuery($this->connection, 'agg_users')
            ->join('agg_posts', 'agg_users.id', '=', 'agg_posts.user_id');

        expect($joined()->count())->toBe(3)
            ->and($joined()->where('agg_posts.title', '=', 'one')->count())->toBe(1);
    });
});
