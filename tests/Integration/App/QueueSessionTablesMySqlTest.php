<?php

declare(strict_types=1);

use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Introspection\IntrospectorInterface;
use Marko\Database\MySql\Tests\Fixtures\IntegrationDatabase;

require_once __DIR__ . '/QueueSessionTables.php';

/*
 * A fresh `db:migrate` creates the marko/queue-database and marko/session-database tables on MySQL, and the queue
 * worker, session handler and TruncateDatabase work on them (#337). CI also runs this file against MariaDB 11.8 and
 * 10.11. Runs on the database-mysql driver tests' server (MARKO_TEST_MYSQL_*) in a database of its own; without
 * MARKO_TEST_MYSQL_HOST it skips, and with MARKO_INTEGRATION_REQUIRED set it fails instead. See
 * QueueSessionTables.php for the cases. It also covers `db:status` on MySQL: before and after the first
 * `db:migrate`, and with the migrations table missing (#1094).
 */

pest()->group('integration-services');

beforeEach(function (): void {
    $server = IntegrationDatabase::config();

    if ($server === null) {
        $this->markTestSkipped(IntegrationDatabase::SKIP_REASON);
    }

    setUpQueueSessionTest($this, freshQueueSessionMySqlDatabase($server));
});

afterEach(fn () => tearDownIntegrationTest($this));

describe('queue and session tables on MySQL', function (): void {
    queueSessionTableCases();
});

describe('db:status on MySQL', function (): void {
    it('shows the migration status before and after the first migration', function (): void {
        $before = runIntegrationCommand($this->app, 'db:status');

        migrateQueueSessionProject($this->app);

        $after = runIntegrationCommand($this->app, 'db:status');

        expect($before['exitCode'])->toBe(0, $before['output'])
            ->and($before['output'])->toContain('No migrations found.')
            ->and($after['exitCode'])->toBe(0, $after['output'])
            ->and($after['output'])
            ->toContain('Applied Schema Migrations:')
            ->toContain('Schema: 3 applied, 0 pending')
            ->not->toContain('Pending Schema Migrations:');
    })->issue(1094);

    it(
        'shows every migration as pending from db:status when the migrations table is missing, without creating it',
        function (): void {
            migrateQueueSessionProject($this->app);
            $container = $this->app->container;
            $container->get(ConnectionInterface::class)->execute('DROP TABLE `migrations`');
            $introspector = $container->get(IntrospectorInterface::class);

            $result = runIntegrationCommand($this->app, 'db:status');

            expect($result['exitCode'])->toBe(0, $result['output'])
                ->and($result['output'])
                ->toContain('Pending Schema Migrations:')
                ->toContain('Schema: 0 applied, 3 pending')
                ->not->toContain('Applied Schema Migrations:')
                ->and($introspector->tableExists('migrations'))->toBeFalse();
        },
    )->issue(1094);
});
