<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Marko\Core\Container\Container;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Query\Sql;
use Marko\Database\Sqlite\Connection\SqliteConnection;
use Marko\Database\Sqlite\Query\SqliteQueryBuilderFactory;

describe('SQLite expression updates', function (): void {
    it('updates with expressions and increments on a real server', function (): void {
        $connection = new SqliteConnection(
            DatabaseConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']),
        );
        $connection->execute(
            'CREATE TABLE expression_update_jobs (id INTEGER PRIMARY KEY, attempts INTEGER NOT NULL DEFAULT 0, '
            . 'started_at TEXT NULL, price NUMERIC NOT NULL DEFAULT 1.00)',
        );
        $connection->execute(
            'INSERT INTO expression_update_jobs (id, attempts, started_at) VALUES (1, 0, NULL), (2, 0, ?)',
            ['2026-01-01 00:00:00'],
        );
        $jobs = fn () => new SqliteQueryBuilderFactory($connection, new Container())
            ->create()
            ->table('expression_update_jobs');
        $date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('UTC'));

        $jobs()->update([
            'attempts' => Sql::expr('attempts + 1'),
            'started_at' => Sql::expr('COALESCE(started_at, ?)', [$date]),
        ]);
        $jobs()->where('id', '=', 1)->increment('attempts');
        $jobs()->where('id', '=', 1)->increment('attempts', -2);
        $jobs()->where('id', '=', 1)->increment('price', 0.1);
        $rows = $connection->query(
            'SELECT id, attempts, started_at, CAST(price AS TEXT) AS price FROM expression_update_jobs ORDER BY id',
        );

        expect($rows[0]['attempts'])->toBe(0)
            ->and($rows[1]['attempts'])->toBe(1)
            ->and($rows[0]['started_at'])->toBe('2026-03-01 12:00:00')
            ->and($rows[1]['started_at'])->toBe('2026-01-01 00:00:00')
            ->and($rows[0]['price'])->toBe('1.1')
            ->and($rows[1]['price'])->toBe('1');
    });
});
