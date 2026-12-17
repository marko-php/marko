<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Marko\Core\Container\Container;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Sqlite\Connection\SqliteConnection;
use Marko\Database\Sqlite\Query\SqliteQueryBuilderFactory;

enum SqliteValueConversionStatus: string
{
    case Published = 'published';
    case Draft = 'draft';
}

describe('SQLite query value conversion', function (): void {
    it('finds a row by the date and enum it was inserted with', function (): void {
        $connection = new SqliteConnection(
            DatabaseConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']),
        );
        $connection->execute(
            'CREATE TABLE value_conversion_posts (id INTEGER PRIMARY KEY, created_at TEXT NOT NULL, '
            . 'status TEXT NOT NULL)',
        );
        $factory = new SqliteQueryBuilderFactory(
            $connection,
            new Container(),
            databaseTimezoneConfig: DatabaseTimezoneConfig::fromName('Asia/Tokyo'),
        );
        $date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('America/New_York'));

        $id = $factory->create()->table('value_conversion_posts')->insert([
            'created_at' => $date,
            'status' => SqliteValueConversionStatus::Published,
        ]);
        $factory->create()->table('value_conversion_posts')->insert([
            'created_at' => $date,
            'status' => SqliteValueConversionStatus::Draft,
        ]);
        $found = $factory->create()
            ->table('value_conversion_posts')
            ->where('created_at', '=', $date)
            ->whereIn('status', [SqliteValueConversionStatus::Published])
            ->get();
        $stored = $connection->query('SELECT created_at FROM value_conversion_posts WHERE id = ?', [$id]);

        expect(array_column($found, 'id'))->toBe([$id])
            ->and($stored[0]['created_at'])->toBe('2026-03-02 02:00:00');
    });
});
