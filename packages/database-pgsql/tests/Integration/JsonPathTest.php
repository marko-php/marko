<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Integration;

use Marko\Core\Container\Container;
use Marko\Database\PgSql\Connection\PgSqlConnection;
use Marko\Database\PgSql\Query\PgSqlQueryBuilderFactory;
use Marko\Database\PgSql\Tests\Fixtures\IntegrationDatabase;
use Marko\Database\Query\QueryBuilderInterface;
use SortDirection;

/*
 * Sorting and filtering by a nested JSON path ('data->n->>k') against a real
 * PostgreSQL server. Uses the MARKO_TEST_PGSQL_* variables and skips when they
 * are unset (fails with MARKO_INTEGRATION_REQUIRED set). Creates and drops the
 * json_path_posts table. Part of the integration-services group.
 */

function pgsqlJsonPathQuery(
    PgSqlConnection $connection,
): QueryBuilderInterface {
    return new PgSqlQueryBuilderFactory($connection, new Container())->create()->table('json_path_posts');
}

pest()->group('integration-services');

beforeEach(function (): void {
    $config = IntegrationDatabase::config();

    if ($config === null) {
        $this->markTestSkipped(IntegrationDatabase::SKIP_REASON);
    }

    $this->connection = new PgSqlConnection($config);

    $this->connection->execute('DROP TABLE IF EXISTS json_path_posts');
    $this->connection->execute('CREATE TABLE json_path_posts (id INT PRIMARY KEY, data JSONB NOT NULL)');
    $this->connection->execute(
        'INSERT INTO json_path_posts VALUES '
        . '(1, \'{"n":{"k":"z"}}\'), (2, \'{"n":{"k":"a"}}\'), (3, \'{"n":{"k":"m"}}\')',
    );
});

afterEach(function (): void {
    if (isset($this->connection)) {
        $this->connection->execute('DROP TABLE IF EXISTS json_path_posts');
        $this->connection->disconnect();
    }
});

describe('PostgreSQL JSON paths', function (): void {
    it('sorts rows by a nested JSON value', function (): void {
        $ascending = pgsqlJsonPathQuery($this->connection)->orderBy('data->n->>k')->get();
        $descending = pgsqlJsonPathQuery($this->connection)->orderBy('data->n->>k', SortDirection::Descending)->get();

        expect(array_column($ascending, 'id'))->toBe([2, 3, 1])
            ->and(array_column($descending, 'id'))->toBe([1, 3, 2]);
    });

    it('filters on a nested JSON value with a mixed path', function (): void {
        $rows = pgsqlJsonPathQuery($this->connection)->where('data->n->>k', '=', 'a')->get();

        expect(array_column($rows, 'id'))->toBe([2]);
    });
});
