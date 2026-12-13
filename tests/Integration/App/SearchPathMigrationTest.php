<?php

declare(strict_types=1);

/*
 * db:migrate, db:diff and db:status on a PostgreSQL database whose search_path starts with a schema other than
 * public (#1103). The tables of the queue and session packages and the migrations table are created in that
 * schema, and none in public, so the introspector must look where the connection creates its tables. Runs on the
 * fixture app's server (DB_*) in a database of its own, with its path set on the database, and boots the app
 * after that so every connection it opens starts with that path.
 */

const SEARCH_PATH_APP_SCHEMA = 'search_path_app';

pest()->group('integration-services');

beforeEach(function (): void {
    $reason = integrationServicesSkipReason();

    if ($reason !== null) {
        $this->markTestSkipped($reason);
    }

    $config = freshQueueSessionPgSqlDatabase();
    $this->pdo = new PDO(
        sprintf('pgsql:host=%s;port=%d;dbname=%s', $config['host'], $config['port'], $config['database']),
        $config['username'],
        $config['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $this->pdo->exec('CREATE SCHEMA ' . SEARCH_PATH_APP_SCHEMA);
    $this->pdo->exec(sprintf(
        'ALTER DATABASE "%s" SET search_path TO %s, public',
        $config['database'],
        SEARCH_PATH_APP_SCHEMA,
    ));

    setUpQueueSessionTest($this, $config);
});

afterEach(function (): void {
    $this->pdo = null;
    tearDownIntegrationTest($this);
});

it(
    'reports no changes from db:diff after db:migrate on a search_path other than public',
    function (): void {
        $tablesIn = fn (string $schema): array => array_column($this->pdo->query(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = '$schema' ORDER BY table_name",
        )->fetchAll(PDO::FETCH_ASSOC), 'table_name');

        $migrate = migrateQueueSessionProject($this->app);
        $diff = runIntegrationCommand($this->app, 'db:diff');
        $second = migrateQueueSessionProject($this->app);
        $status = runIntegrationCommand($this->app, 'db:status');

        expect($migrate['exitCode'])->toBe(0, $migrate['output'])
            ->and($tablesIn(SEARCH_PATH_APP_SCHEMA))->toContain('failed_jobs', 'jobs', 'sessions', 'migrations')
            ->and($tablesIn('public'))->toBeEmpty()
            ->and($diff['exitCode'])->toBe(0, $diff['output'])
            ->and($diff['output'])->toContain('No changes detected.')
            ->and($second['exitCode'])->toBe(0, $second['output'])
            ->and($second['output'])->toContain('Nothing to migrate.')
            ->and($second['output'])->not->toContain('Generated:')
            ->and($status['exitCode'])->toBe(0, $status['output'])
            ->and($status['output'])->toContain('Applied Schema Migrations:')
            ->and($status['output'])->not->toContain('Pending Schema Migrations:');
    },
)->issue(1103);
