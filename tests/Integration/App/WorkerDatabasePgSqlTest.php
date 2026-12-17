<?php

declare(strict_types=1);

require_once __DIR__ . '/WorkerDatabases.php';

/*
 * TestDatabase gives every parallel test token its own PostgreSQL database, created and migrated when missing
 * (#858). Runs on the fixture app's server (DB_*), in databases that no other case uses; see WorkerDatabases.php.
 */

pest()->group('integration-services');

beforeEach(function (): void {
    $reason = integrationServicesSkipReason();

    if ($reason !== null) {
        $this->markTestSkipped($reason);
    }
});

it('creates and migrates a PostgreSQL database per worker token', function (): void {
    $env = getenv();
    $server = [
        'driver' => 'pgsql',
        'host' => $env['DB_HOST'],
        'port' => (int) ($env['DB_PORT'] ?? 5432),
        // Named before any token is set, so it is the same name whatever process runs the test.
        'database' => integrationDatabaseName([...$env, 'TEST_TOKEN' => '']) . '_workers',
        'username' => $env['DB_USERNAME'] ?? 'marko',
        'password' => $env['DB_PASSWORD'] ?? 'marko',
    ];

    assertWorkerDatabases($server, workerDatabaseServerOperations($server));
})->issue(858);
