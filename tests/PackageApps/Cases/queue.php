<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Queue\Exceptions\QueueException;
use Marko\Queue\FailedJobRepositoryInterface;
use Marko\Queue\QueueInterface;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Queue\FailingJob;
use PackageApps\Queue\FailingServiceJob;
use PackageApps\Queue\JobWithoutHandle;
use PackageApps\Queue\OrderShipped;
use PackageApps\Queue\RecordingJob;
use PackageApps\Queue\ServiceJob;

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
        'app/package-app/src/JobRecorder.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Queue;

            class JobRecorder
            {
                public function record(
                    string $entry,
                ): void {
                    file_put_contents(getcwd() . '/storage/job-recorder.txt', $entry . "\n", FILE_APPEND);
                }
            }
            PHP,
        'app/package-app/src/ServiceJob.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Queue;

            use Marko\Queue\Job;

            class ServiceJob extends Job
            {
                public function __construct(
                    public readonly string $data,
                ) {}

                public function handle(
                    JobRecorder $recorder,
                ): void {
                    $recorder->record('handled ' . $this->data);
                }
            }
            PHP,
        'app/package-app/src/FailingServiceJob.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Queue;

            use Marko\Queue\FailableJobInterface;
            use Marko\Queue\Job;
            use RuntimeException;
            use Throwable;

            class FailingServiceJob extends Job implements FailableJobInterface
            {
                public function handle(
                    JobRecorder $recorder,
                ): void {
                    $recorder->record('started');

                    throw new RuntimeException('The mail server refused the message');
                }

                public function failed(
                    Throwable $exception,
                    JobRecorder $recorder,
                ): void {
                    $recorder->record('failed ' . $exception->getMessage());
                }
            }
            PHP,
        'app/package-app/src/OrderShipped.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Queue;

            use Marko\Core\Event\Event;

            class OrderShipped extends Event
            {
                public function __construct(
                    public readonly string $orderId,
                ) {}
            }
            PHP,
        'app/package-app/src/RecordShipmentObserver.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Queue;

            use Marko\Core\Attributes\Observer;

            #[Observer(event: OrderShipped::class, async: true)]
            readonly class RecordShipmentObserver
            {
                public function __construct(
                    private JobRecorder $recorder,
                ) {}

                /** @noinspection PhpUnused */
                public function handle(
                    OrderShipped $event,
                ): void {
                    $this->recorder->record('observed ' . $event->orderId);
                }
            }
            PHP,
        'app/package-app/src/JobWithoutHandle.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Queue;

            use Marko\Queue\Job;

            class JobWithoutHandle extends Job {}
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

        $recorderFile = getcwd() . '/storage/job-recorder.txt';

        $queue->push(new ServiceJob('order 17'));
        $service = runIntegrationCommand($app, 'queue:work', ['--once']);

        expect($service['exitCode'])->toBe(0, $service['output'])
            ->and(file_exists($recorderFile))->toBeTrue()
            ->and(file($recorderFile, FILE_IGNORE_NEW_LINES))->toBe(['handled order 17'])
            ->and($queue->size())->toBe(0);

        $queue->push(new FailingServiceJob());
        $failingService = runIntegrationCommand($app, 'queue:work', ['--once']);

        expect($failingService['exitCode'])->toBe(0, $failingService['output'])
            ->and(file($recorderFile, FILE_IGNORE_NEW_LINES))->toBe([
                'handled order 17',
                'started',
                'failed The mail server refused the message',
            ])
            ->and($failedJobs->count())->toBe(2);

        $observedBefore = file($recorderFile, FILE_IGNORE_NEW_LINES);
        $app->container->get(EventDispatcherInterface::class)->dispatch(new OrderShipped('order 99'));
        $notRunYet = file($recorderFile, FILE_IGNORE_NEW_LINES);
        $observed = runIntegrationCommand($app, 'queue:work', ['--once']);

        expect($queue->size())->toBe(0)
            ->and($notRunYet)->toBe($observedBefore)
            ->and($observed['exitCode'])->toBe(0, $observed['output'])
            ->and(file($recorderFile, FILE_IGNORE_NEW_LINES))->toBe([...$observedBefore, 'observed order 99'])
            ->and($failedJobs->count())->toBe(2)
            ->and(fn () => $queue->push(new JobWithoutHandle()))->toThrow(QueueException::class)
            ->and($queue->size())->toBe(0);
    },
);
