<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Integration;

use Marko\Core\Container\Container;
use Marko\Database\PgSql\Connection\PgSqlConnection;
use Marko\Database\PgSql\Query\PgSqlQueryBuilderFactory;
use Marko\Database\PgSql\Tests\Fixtures\IntegrationDatabase;
use Marko\Database\Query\Sql;

/*
 * updateReturning() against a real PostgreSQL server. Uses the MARKO_TEST_PGSQL_* variables and skips when they
 * are unset (fails with MARKO_INTEGRATION_REQUIRED set). Creates and drops the update_returning_jobs table. Part
 * of the integration-services group.
 */

pest()->group('integration-services');

beforeEach(function (): void {
    $config = IntegrationDatabase::config();

    if ($config === null) {
        $this->markTestSkipped(IntegrationDatabase::SKIP_REASON);
    }

    $this->connection = new PgSqlConnection($config);
    $this->connection->execute('DROP TABLE IF EXISTS update_returning_jobs');
    $this->connection->execute(
        'CREATE TABLE update_returning_jobs (id INT PRIMARY KEY, status VARCHAR(20) NOT NULL, '
        . 'attempts INT NOT NULL DEFAULT 0)',
    );
    $this->connection->execute(
        "INSERT INTO update_returning_jobs (id, status, attempts) VALUES (1, 'queued', 0), (2, 'queued', 5), "
        . "(3, 'done', 0)",
    );
    $this->jobs = fn () => new PgSqlQueryBuilderFactory($this->connection, new Container())
        ->create()
        ->table('update_returning_jobs');
});

afterEach(function (): void {
    if (isset($this->connection)) {
        $this->connection->execute('DROP TABLE IF EXISTS update_returning_jobs');
        $this->connection->disconnect();
    }
});

describe('PostgreSQL updateReturning()', function (): void {
    it('returns the updated rows on a real database', function (): void {
        $rows = ($this->jobs)()
            ->where('status', '=', 'queued')
            ->updateReturning(
                ['status' => 'running', 'attempts' => Sql::expr('attempts + ?', [1])],
                ['id', 'status', 'attempts'],
            );
        $all = ($this->jobs)()->where('id', '=', 3)->updateReturning(['status' => 'archived'], ['*']);
        usort($rows, fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        expect($rows)->toBe([
            ['id' => 1, 'status' => 'running', 'attempts' => 1],
            ['id' => 2, 'status' => 'running', 'attempts' => 6],
        ])
            ->and($all)->toBe([['id' => 3, 'status' => 'archived', 'attempts' => 0]]);
    });
});
