<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Integration;

use Marko\Core\Container\Container;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Query\Sql;
use Marko\Database\Sqlite\Connection\SqliteConnection;
use Marko\Database\Sqlite\Query\SqliteQueryBuilderFactory;

describe('SQLite updateReturning()', function (): void {
    it('returns the updated rows on a real database', function (): void {
        $connection = new SqliteConnection(
            DatabaseConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']),
        );
        $connection->execute(
            'CREATE TABLE update_returning_jobs (id INTEGER PRIMARY KEY, status TEXT NOT NULL, '
            . 'attempts INTEGER NOT NULL DEFAULT 0)',
        );
        $connection->execute(
            "INSERT INTO update_returning_jobs (id, status, attempts) VALUES (1, 'queued', 0), (2, 'queued', 5), "
            . "(3, 'done', 0)",
        );
        $jobs = fn () => new SqliteQueryBuilderFactory($connection, new Container())
            ->create()
            ->table('update_returning_jobs');

        $rows = $jobs()
            ->where('status', '=', 'queued')
            ->updateReturning(
                ['status' => 'running', 'attempts' => Sql::expr('attempts + ?', [1])],
                ['id', 'status', 'attempts'],
            );
        $all = $jobs()->where('id', '=', 3)->updateReturning(['status' => 'archived'], ['*']);
        usort($rows, fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        expect($rows)->toBe([
            ['id' => 1, 'status' => 'running', 'attempts' => 1],
            ['id' => 2, 'status' => 'running', 'attempts' => 6],
        ])
            ->and($all)->toBe([['id' => 3, 'status' => 'archived', 'attempts' => 0]]);
    });
});
