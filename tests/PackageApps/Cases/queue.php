<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Queue\FailedJobRepositoryInterface;
use Marko\Queue\QueueInterface;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Queue\FailingJob;
use PackageApps\Queue\RecordingJob;

return new PackageCase(
    with: ['queue-database', 'database-sqlite', 'log-file', 'encryption-openssl'],
    env: ['ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32))],
    files: [
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'driver' => 'sqlite',
                'database' => 'storage/database.sqlite',
            ];
            PHP,
        // The first failure is final, so one run of the worker fills queue:failed
        'config/queue.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'max_attempts' => 1,
                'backoff' => 0,
            ];
            PHP,
        ...packageAppModule('PackageApps\\Queue\\'),
        'app/package-app/src/RecordingJob.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Queue;

            use Marko\Queue\Job;

            class RecordingJob extends Job
            {
                public function __construct(
                    public readonly string $markerPath,
                    public readonly string $message,
                ) {}

                public function handle(): void
                {
                    file_put_contents($this->markerPath, $this->message);
                }
            }
            PHP,
        'app/package-app/src/FailingJob.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Queue;

            use Marko\Queue\Job;
            use RuntimeException;

            class FailingJob extends Job
            {
                public function handle(): void
                {
                    throw new RuntimeException('The payment gateway is down');
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        migratePackageApp($app);

        $queue = $app->container->get(QueueInterface::class);
        $failedJobs = $app->container->get(FailedJobRepositoryInterface::class);
        $marker = getcwd() . '/storage/recorded.txt';

        $queue->push(new RecordingJob($marker, 'recorded by the worker'));
        $waiting = $queue->size();
        $existedBefore = file_exists($marker);

        $result = runIntegrationCommand($app, 'queue:work', ['--once']);

        expect($waiting)->toBe(1)
            ->and($existedBefore)->toBeFalse()
            ->and($result['exitCode'])->toBe(0, $result['output'])
            ->and(file_get_contents($marker))->toBe('recorded by the worker')
            ->and($queue->size())->toBe(0)
            ->and($failedJobs->count())->toBe(0);

        $queue->push(new FailingJob());
        $failing = runIntegrationCommand($app, 'queue:work', ['--once']);
        $listing = runIntegrationCommand($app, 'queue:failed');
        $failed = $failedJobs->all();

        expect($failing['exitCode'])->toBe(0, $failing['output'])
            ->and($queue->size())->toBe(0)
            ->and($failed)->toHaveCount(1)
            ->and($failed[0]->exception)->toContain('The payment gateway is down')
            ->and($listing['output'])->toContain($failed[0]->id)
            ->toContain('Total: 1 failed job');
    },
);
