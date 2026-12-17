<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Marko\Core\Container\Container;
use Marko\Database\PgSql\Connection\PgSqlConnection;
use Marko\Database\PgSql\Query\PgSqlQueryBuilderFactory;
use Marko\Database\PgSql\Tests\Fixtures\IntegrationDatabase;
use Marko\Database\Query\Sql;

/*
 * update() with SQL expressions and increment() against a real PostgreSQL server, which prepares natively:
 * a bound date, integer or decimal in an expression must reach the server in a type it accepts. Uses the
 * MARKO_TEST_PGSQL_* variables and skips when they are unset (fails with MARKO_INTEGRATION_REQUIRED set). Creates
 * and drops the expression_update_jobs table. Part of the integration-services group.
 */

pest()->group('integration-services');

beforeEach(function (): void {
    $config = IntegrationDatabase::config();

    if ($config === null) {
        $this->markTestSkipped(IntegrationDatabase::SKIP_REASON);
    }

    $this->connection = new PgSqlConnection($config);
    $this->connection->execute('DROP TABLE IF EXISTS expression_update_jobs');
    $this->connection->execute(
        'CREATE TABLE expression_update_jobs (id INT PRIMARY KEY, attempts INT NOT NULL DEFAULT 0, '
        . 'started_at TIMESTAMP WITHOUT TIME ZONE NULL, price DECIMAL(10, 2) NOT NULL DEFAULT 1.00)',
    );
    $this->connection->execute(
        'INSERT INTO expression_update_jobs (id, attempts, started_at) VALUES (1, 0, NULL), (2, 0, ?)',
        ['2026-01-01 00:00:00'],
    );
    $this->jobs = fn () => new PgSqlQueryBuilderFactory($this->connection, new Container())
        ->create()
        ->table('expression_update_jobs');
});

afterEach(function (): void {
    if (isset($this->connection)) {
        $this->connection->execute('DROP TABLE IF EXISTS expression_update_jobs');
        $this->connection->disconnect();
    }
});

describe('PostgreSQL expression updates', function (): void {
    it('updates with expressions and increments on a real server', function (): void {
        $date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('UTC'));

        ($this->jobs)()->update([
            'attempts' => Sql::expr('attempts + 1'),
            'started_at' => Sql::expr('COALESCE(started_at, ?)', [$date]),
        ]);
        ($this->jobs)()->where('id', '=', 1)->increment('attempts');
        ($this->jobs)()->where('id', '=', 1)->increment('attempts', -2);
        ($this->jobs)()->where('id', '=', 1)->increment('price', 0.1);
        $rows = $this->connection->query(
            'SELECT id, attempts, CAST(started_at AS TEXT) AS started_at, CAST(price AS TEXT) AS price '
            . 'FROM expression_update_jobs ORDER BY id',
        );

        expect($rows[0]['attempts'])->toBe(0)
            ->and($rows[1]['attempts'])->toBe(1)
            ->and($rows[0]['started_at'])->toBe('2026-03-01 12:00:00')
            ->and($rows[1]['started_at'])->toBe('2026-01-01 00:00:00')
            ->and($rows[0]['price'])->toBe('1.10')
            ->and($rows[1]['price'])->toBe('1.00');
    });
});
