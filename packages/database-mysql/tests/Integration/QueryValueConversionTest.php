<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Marko\Core\Container\Container;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\MySql\Connection\MySqlConnection;
use Marko\Database\MySql\Query\MySqlQueryBuilderFactory;
use Marko\Database\MySql\Tests\Fixtures\IntegrationDatabase;

/*
 * A date and a backed enum given to the query builder bind as their database values against a real MySQL or
 * MariaDB server: the date in database.timezone, written into a DATETIME column that has no time zone of its
 * own. Uses the MARKO_TEST_MYSQL_* variables and skips when they are unset (fails with MARKO_INTEGRATION_REQUIRED
 * set). Creates and drops the value_conversion_posts table. Part of the integration-services group.
 */

enum MySqlValueConversionStatus: string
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

    $this->connection = new MySqlConnection($config);
    $this->connection->execute('DROP TABLE IF EXISTS value_conversion_posts');
    $this->connection->execute(
        'CREATE TABLE value_conversion_posts (id INT AUTO_INCREMENT PRIMARY KEY, created_at DATETIME NOT NULL, '
        . 'status VARCHAR(20) NOT NULL)',
    );
});

afterEach(function (): void {
    if (isset($this->connection)) {
        $this->connection->execute('DROP TABLE IF EXISTS value_conversion_posts');
        $this->connection->disconnect();
    }
});

describe('MySQL query value conversion', function (): void {
    it('finds a row by the date and enum it was inserted with', function (): void {
        $factory = new MySqlQueryBuilderFactory(
            $this->connection,
            new Container(),
            databaseTimezoneConfig: DatabaseTimezoneConfig::fromName('Asia/Tokyo'),
        );
        $date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('America/New_York'));

        $id = $factory->create()->table('value_conversion_posts')->insert([
            'created_at' => $date,
            'status' => MySqlValueConversionStatus::Published,
        ]);
        $factory->create()->table('value_conversion_posts')->insert([
            'created_at' => $date,
            'status' => MySqlValueConversionStatus::Draft,
        ]);
        $found = $factory->create()
            ->table('value_conversion_posts')
            ->where('created_at', '=', $date)
            ->whereIn('status', [MySqlValueConversionStatus::Published])
            ->get();
        $stored = $this->connection->query(
            'SELECT CAST(created_at AS CHAR) AS created_at FROM value_conversion_posts WHERE id = ?',
            [$id],
        );

        expect(array_column($found, 'id'))->toBe([$id])
            ->and($stored[0]['created_at'])->toBe('2026-03-02 02:00:00');
    });
});
