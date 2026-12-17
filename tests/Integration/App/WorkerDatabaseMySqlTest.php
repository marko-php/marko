<?php

declare(strict_types=1);

use Marko\Database\MySql\Tests\Fixtures\IntegrationDatabase;

require_once __DIR__ . '/WorkerDatabases.php';

/*
 * TestDatabase gives every parallel test token its own MySQL database, created and migrated when missing (#858).
 * CI also runs this file against MariaDB 11.8 and 10.11. Runs on the database-mysql driver tests' server
 * (MARKO_TEST_MYSQL_*), in databases of their own; without MARKO_TEST_MYSQL_HOST it skips, and with
 * MARKO_INTEGRATION_REQUIRED set it fails instead. See WorkerDatabases.php.
 */

pest()->group('integration-services');

beforeEach(function (): void {
    $this->server = IntegrationDatabase::config();

    if ($this->server === null) {
        $this->markTestSkipped(IntegrationDatabase::SKIP_REASON);
    }
});

it('creates and migrates a MySQL database per worker token', function (): void {
    $server = [
        'driver' => 'mysql',
        'host' => $this->server->host,
        'port' => $this->server->port,
        'database' => $this->server->database . '_workers',
        'username' => $this->server->username,
        'password' => $this->server->password,
    ];

    assertWorkerDatabases($server, workerDatabaseServerOperations($server));
})->issue(858);
