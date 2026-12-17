<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Marko\Core\Container\Container;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\PgSql\Connection\PgSqlConnection;
use Marko\Database\PgSql\Query\PgSqlQueryBuilderFactory;
use Marko\Database\PgSql\Tests\Fixtures\IntegrationDatabase;

/*
 * A date and a backed enum given to the query builder bind as their database values against a real PostgreSQL
 * server: the date in database.timezone, written into a TIMESTAMP column that has no time zone. Uses the
 * MARKO_TEST_PGSQL_* variables and skips when they are unset (fails with MARKO_INTEGRATION_REQUIRED set). Creates
 * and drops the value_conversion_posts table. Part of the integration-services group.
 */

enum PgSqlValueConversionStatus: string
{
    case Published = 'published';
    case Draft = 'draft';
}

pest()->group('integration-services');

beforeEach(function (): void {
    $config = IntegrationDatabase::config();

    if ($config === null) {
        $this->markTestSkipped(IntegrationDatabase::SKIP_REASON);
    }

    $this->connection = new PgSqlConnection($config);
    $this->connection->execute('DROP TABLE IF EXISTS value_conversion_posts');
    $this->connection->execute(
        'CREATE TABLE value_conversion_posts (id SERIAL PRIMARY KEY, created_at TIMESTAMP WITHOUT TIME ZONE NOT NULL, '
        . 'status VARCHAR(20) NOT NULL)',
    );
});

afterEach(function (): void {
    if (isset($this->connection)) {
        $this->connection->execute('DROP TABLE IF EXISTS value_conversion_posts');
        $this->connection->disconnect();
    }
});

describe('PostgreSQL query value conversion', function (): void {
    it('finds a row by the date and enum it was inserted with', function (): void {
        $factory = new PgSqlQueryBuilderFactory(
            $this->connection,
            new Container(),
            databaseTimezoneConfig: DatabaseTimezoneConfig::fromName('Asia/Tokyo'),
        );
        $date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('America/New_York'));

        $id = $factory->create()->table('value_conversion_posts')->insert([
            'created_at' => $date,
            'status' => PgSqlValueConversionStatus::Published,
        ]);
        $factory->create()->table('value_conversion_posts')->insert([
            'created_at' => $date,
            'status' => PgSqlValueConversionStatus::Draft,
        ]);
        $found = $factory->create()
            ->table('value_conversion_posts')
            ->where('created_at', '=', $date)
            ->whereIn('status', [PgSqlValueConversionStatus::Published])
            ->get();
        $stored = $this->connection->query(
            'SELECT created_at::text AS created_at FROM value_conversion_posts WHERE id = ?',
            [$id],
        );

        expect(array_column($found, 'id'))->toBe([$id])
            ->and($stored[0]['created_at'])->toBe('2026-03-02 02:00:00');
    });
});
