<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Integration;

use Marko\Core\Container\Container;
use Marko\Core\Environment\AppEnvironment;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\MySql\Connection\MySqlConnection;
use Marko\Database\MySql\Connection\MySqlConnectionFactory;
use Marko\Database\MySql\Sql\MySqlIdentifier;
use Marko\Database\MySql\Testing\MySqlDatabaseCreator;
use Marko\Database\MySql\Tests\Fixtures\IntegrationDatabase;

/*
 * The creator against a real MySQL or MariaDB server: it creates databases with a unique name, a dot and a
 * backtick in them, and drops them again. The server user needs the right to create databases.
 *
 * Settings come from tests/Fixtures/IntegrationDatabase. With MARKO_INTEGRATION_REQUIRED set (CI), a missing host
 * fails instead of skipping. Part of the integration-services group.
 */

pest()->group('integration-services');

beforeEach(function (): void {
    $config = IntegrationDatabase::config();

    if ($config === null) {
        $this->markTestSkipped(IntegrationDatabase::SKIP_REASON);
    }

    $this->config = $config;
    $this->creator = new MySqlDatabaseCreator(
        new AppEnvironment(['APP_ENV' => 'testing']),
        new MySqlConnectionFactory(new Container()),
    );
    $this->created = [];
});

afterEach(function (): void {
    if (($this->created ?? []) === []) {
        return;
    }

    $admin = new MySqlConnection($this->config->withDatabase('information_schema'));

    foreach ($this->created as $name) {
        $admin->execute('DROP DATABASE IF EXISTS ' . MySqlIdentifier::quoteWhole($name));
    }

    $admin->disconnect();
});

it('creates a MySQL database that takes a table, and reports an existing one', function (string $prefix): void {
    $name = $prefix . bin2hex(random_bytes(8));
    $this->created[] = $name;
    $config = DatabaseConfig::fromArray([
        'driver' => 'mysql',
        'host' => $this->config->host,
        'port' => $this->config->port,
        'database' => $name,
        'username' => $this->config->username,
        'password' => $this->config->password,
    ]);

    $first = $this->creator->createIfMissing($config);
    $second = $this->creator->createIfMissing($config);

    $connection = new MySqlConnection($config);
    $connection->execute('CREATE TABLE creator_probe (id INT PRIMARY KEY)');
    $connection->execute('INSERT INTO creator_probe (id) VALUES (1)');
    $rows = $connection->query('SELECT id FROM creator_probe');
    $connection->disconnect();

    expect($first)->toBeTrue()
        ->and($second)->toBeFalse()
        ->and($rows)->toBe([['id' => 1]]);
})->with([
    'a plain name' => ['marko_creator_'],
    'a name with a dot' => ['marko_creator.dot_'],
    'a name with a backtick' => ['marko_creator`tick_'],
]);
