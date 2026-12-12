<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    files: packageAppModule(
        'PackageApps\\Scheduler\\',
        <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\Core\Path\ProjectPaths;
            use Marko\Scheduler\Schedule;

            return [
                'boot' => function (
                    Schedule $schedule,
                    ProjectPaths $paths,
                ): void {
                    $schedule->call(function () use ($paths): void {
                        file_put_contents($paths->base . '/storage/due-task.txt', 'the due task ran');
                    })->everyMinute()->description('every minute task');

                    // The 30th of February never comes
                    $schedule->call(function () use ($paths): void {
                        file_put_contents($paths->base . '/storage/not-due-task.txt', 'the task that is never due ran');
                    })->cron('0 0 30 2 *')->description('never due task');
                },
            ];
            PHP,
    ),
    use: function (Application $app): void {
        $dueMarker = getcwd() . '/storage/due-task.txt';
        $notDueMarker = getcwd() . '/storage/not-due-task.txt';

        $result = runIntegrationCommand($app, 'schedule:run');

        expect($result['exitCode'])->toBe(0, $result['output'])
            ->and($result['output'])->toContain('Executed: every minute task')
            ->not->toContain('never due task')
            ->and(file_get_contents($dueMarker))->toBe('the due task ran')
            ->and(file_exists($notDueMarker))->toBeFalse();
    },
);
