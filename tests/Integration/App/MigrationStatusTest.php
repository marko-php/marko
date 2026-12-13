<?php

declare(strict_types=1);

/*
 * db:status against real Postgres (#1094): the migrations table follows the
 * role's search_path, which the PostgreSQL introspector does not look at.
 */

pest()->group('integration-services');

beforeEach(fn () => setUpIntegrationTest($this, migrate: false));

afterEach(fn () => tearDownIntegrationTest($this));

it('shows the migration status before and after the first migration', function (): void {
    $before = runIntegrationCommand($this->app, 'db:status');

    runIntegrationCommand($this->app, 'db:migrate');

    $after = runIntegrationCommand($this->app, 'db:status');

    expect($before['exitCode'])->toBe(0, $before['output'])
        ->and($before['output'])
        ->toContain('Pending Schema Migrations:')
        ->toContain('Schema: 0 applied, 6 pending')
        ->not->toContain('Applied Schema Migrations:')
        ->and($after['exitCode'])->toBe(0, $after['output'])
        ->and($after['output'])
        ->toContain('Applied Schema Migrations:')
        ->toContain('Schema: 6 applied, 0 pending')
        ->not->toContain('Pending Schema Migrations:');
})->issue(1094);
