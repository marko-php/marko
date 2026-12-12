<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\DevServer\Process\PidFile;
use Marko\DevServer\Process\ProcessEntry;
use Marko\Tests\PackageApps\PackageCase;

/*
 * Starting the servers (dev:up, dev:down) is covered by the package's own tests; a case must not start
 * programs on the machine.
 */
return new PackageCase(
    use: function (Application $app): void {
        $fresh = runIntegrationCommand($app, 'dev:status', ['--no-interaction']);

        // A process id no machine hands out, so the entry is stopped
        $app->container->get(PidFile::class)->write([
            new ProcessEntry(
                name: 'web',
                pid: 9999999,
                command: 'php -S localhost:8123',
                port: 8123,
                startedAt: '2026-01-02 03:04:05',
            ),
        ]);
        $listed = runIntegrationCommand($app, 'dev:status', ['--no-interaction']);
        $row = array_values(array_filter(
            explode("\n", $listed['output']),
            fn (string $line): bool => str_starts_with($line, 'web'),
        ));

        expect($fresh['exitCode'])->toBe(0)
            ->and($fresh['output'])->toContain('No development services running.')
            ->and(file_exists(getcwd() . '/.marko/dev.json'))->toBeTrue()
            ->and($listed['exitCode'])->toBe(0)
            ->and($listed['output'])->toContain('NAME')
            ->and($row)->toHaveCount(1)
            ->and(preg_split('/\s+/', trim($row[0]), 5))
            ->toBe(['web', '9999999', 'stopped', '8123', '2026-01-02 03:04:05']);
    },
);
