<?php

declare(strict_types=1);

use Marko\Core\Application;

/*
 * db:migrate and db:diff work through a read/write connection on PostgreSQL (#920): the schema changes run on the
 * write node, and a second app that reads through the replica node finds nothing left to diff. Uses the queue and
 * session fixture, with the database package set built here because the driver package comes from the write node.
 */

pest()->group('integration-services');

beforeEach(function (): void {
    $reason = integrationServicesSkipReason();

    if ($reason !== null) {
        $this->markTestSkipped($reason);
    }
});

afterEach(fn () => tearDownIntegrationTest($this));

it('migrates and diffs through a read/write connection', function (): void {
    $node = freshQueueSessionPgSqlDatabase();

    $this->project = buildIntegrationProject(
        __DIR__ . '/QueueSessionFixture',
        [...QUEUE_SESSION_MODULES, 'database-pgsql', 'database-readwrite'],
    );
    file_put_contents(
        "$this->project/config/database.php",
        "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export([
            'driver' => 'readwrite',
            'connections' => ['write' => $node, 'read' => [$node]],
        ], true) . ";\n",
    );

    $first = Application::boot($this->project);
    $migrated = migrateQueueSessionProject($first);

    expect($migrated['exitCode'])->toBe(0, $migrated['output'])
        ->and($migrated['output'])->toContain('Generated:');

    $second = Application::boot($this->project);
    $diff = runIntegrationCommand($second, 'db:diff');

    expect($diff['exitCode'])->toBe(0, $diff['output'])
        ->and($diff['output'])->toContain('No changes detected.');
})->issue(920);
