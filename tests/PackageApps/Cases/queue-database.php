<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Queue\QueueInterface;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\QueueDatabase\RecordingJob;

return new PackageCase(
    with: ['database-sqlite', 'log-file', 'encryption-openssl'],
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
        ...packageAppModule('PackageApps\\QueueDatabase\\'),
        'app/package-app/src/RecordingJob.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\QueueDatabase;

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
    ],
    use: function (Application $app): void {
        migratePackageApp($app);

        $queue = $app->container->get(QueueInterface::class);
        $connection = $app->container->get(ConnectionInterface::class);
        $marker = getcwd() . '/storage/recorded.txt';

        $result = $queue->push(new RecordingJob($marker, 'recorded by the worker'));
        $rows = $connection->query('SELECT id, queue, attempts FROM jobs');

        expect($result->pushed)->toBeTrue()
            ->and($rows)->toHaveCount(1)
            ->and($rows[0]['id'])->toBe($result->id)
            ->and($rows[0]['queue'])->toBe('default')
            ->and(file_exists($marker))->toBeFalse();

        $worked = runIntegrationCommand($app, 'queue:work', ['--once']);

        expect($worked['exitCode'])->toBe(0, $worked['output'])
            ->and(file_get_contents($marker))->toBe('recorded by the worker')
            ->and($connection->query('SELECT id FROM jobs'))->toBeEmpty()
            ->and($queue->size())->toBe(0);
    },
);
