<?php

declare(strict_types=1);

use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\RequestStateResetter;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Queue\AsyncObserverJob;
use Marko\Queue\Command\WorkCommand;
use Marko\Queue\FailedJob;
use Marko\Queue\FailedJobHandler;
use Marko\Queue\FailedJobRepositoryInterface;
use Marko\Queue\Job;
use Marko\Queue\JobEnvelope;
use Marko\Queue\JobInterface;
use Marko\Queue\JobRunner;
use Marko\Queue\PushResult;
use Marko\Queue\QueueConfig;
use Marko\Queue\QueueInterface;
use Marko\Queue\RetryPolicy;
use Marko\Queue\Sync\NullFailedJobRepository;
use Marko\Queue\Sync\SyncQueue;
use Marko\Queue\Tests\Fixtures\FakeProcessControl;
use Marko\Queue\Tests\Fixtures\InMemoryRestartSignal;
use Marko\Queue\Worker;
use Marko\Queue\WorkerInterface;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeLogger;
use Time\Duration;

function createIntegrationJobEnvelope(
    string $key = 'test-key-for-integration',
): JobEnvelope {
    return new JobEnvelope(new EncryptionConfig(new FakeConfigRepository(['encryption.key' => $key])));
}

function createIntegrationNullContainer(): ContainerInterface
{
    return new class () implements ContainerInterface
    {
        public function get(
            string $id,
        ): never {
            throw new RuntimeException("No container binding for: $id");
        }

        public function has(
            string $id,
        ): bool {
            return false;
        }

        public function bind(
            string $interface,
            string|Closure $implementation,
        ): void {}

        public function singleton(string $id): void {}

        public function instance(
            string $id,
            object $instance,
        ): void {}

        public function call(
            Closure $callable,
        ): mixed {
            return null;
        }

        public function resolvedInstances(
            ?string $interface = null,
        ): array {
            return [];
        }
    };
}

/**
 * Create a test queue config.
 *
 * @param array<string, mixed> $values
 */
function createIntegrationQueueConfig(
    array $values = [],
): QueueConfig {
    // Provide default config values (simulating what config/queue.php provides)
    $defaults = [
        'queue.driver' => 'sync',
        'queue.connection' => 'default',
        'queue.queue' => 'default',
        'queue.retry_after' => 90,
        'queue.max_attempts' => 3,
    ];
    $values = array_merge($defaults, $values);

    return new QueueConfig(new FakeConfigRepository($values));
}

/**
 * Create a test failed job repository that stores in memory.
 */
function createIntegrationFailedJobRepository(): FailedJobRepositoryInterface
{
    return new class () implements FailedJobRepositoryInterface
    {
        /** @var array<string, FailedJob> */
        public array $storedJobs = [];

        public function store(
            FailedJob $failedJob,
        ): void {
            $this->storedJobs[$failedJob->id] = $failedJob;
        }

        public function all(): array
        {
            return array_values($this->storedJobs);
        }

        public function find(
            string $id,
        ): ?FailedJob {
            return $this->storedJobs[$id] ?? null;
        }

        public function delete(
            string $id,
        ): bool {
            if (isset($this->storedJobs[$id])) {
                unset($this->storedJobs[$id]);

                return true;
            }

            return false;
        }

        public function clear(): int
        {
            $count = count($this->storedJobs);
            $this->storedJobs = [];

            return $count;
        }

        public function count(): int
        {
            return count($this->storedJobs);
        }
    };
}

/**
 * Create an in-memory queue implementation for integration testing.
 */
function createInMemoryQueue(): QueueInterface
{
    return new class () implements QueueInterface
    {
        /** @var array<string, array{job: JobInterface, queue: string, availableAt: int}> */
        private array $jobs = [];

        public function push(
            JobInterface $job,
            ?string $queue = null,
        ): PushResult {
            $id = bin2hex(random_bytes(16));
            $job->setId($id);

            $this->jobs[$id] = [
                'job' => $job,
                'queue' => $queue ?? 'default',
                'availableAt' => time(),
            ];

            return PushResult::pushed($id);
        }

        public function later(
            Duration $delay,
            JobInterface $job,
            ?string $queue = null,
        ): PushResult {
            $id = bin2hex(random_bytes(16));
            $job->setId($id);

            $this->jobs[$id] = [
                'job' => $job,
                'queue' => $queue ?? 'default',
                'availableAt' => time() + $delay->seconds,
            ];

            return PushResult::pushed($id);
        }

        public function pop(
            ?string $queue = null,
            bool $block = false,
        ): ?JobInterface {
            $queueName = $queue ?? 'default';
            $now = time();

            foreach ($this->jobs as $id => $data) {
                if (
                    $data['queue'] === $queueName
                    && $data['availableAt'] <= $now
                ) {
                    unset($this->jobs[$id]);

                    return $data['job'];
                }
            }

            return null;
        }

        public function size(
            ?string $queue = null,
        ): int {
            $queueName = $queue ?? 'default';
            $now = time();
            $count = 0;

            foreach ($this->jobs as $data) {
                if (
                    $data['queue'] === $queueName
                    && $data['availableAt'] <= $now
                ) {
                    $count++;
                }
            }

            return $count;
        }

        public function clear(
            ?string $queue = null,
        ): int {
            $queueName = $queue ?? 'default';
            $count = 0;

            foreach ($this->jobs as $id => $data) {
                if ($data['queue'] === $queueName) {
                    unset($this->jobs[$id]);
                    $count++;
                }
            }

            return $count;
        }

        public function delete(
            string $jobId,
        ): bool {
            if (isset($this->jobs[$jobId])) {
                unset($this->jobs[$jobId]);

                return true;
            }

            return false;
        }

        public function release(
            JobInterface $job,
            ?Duration $delay = null,
        ): bool {
            // For released jobs, we need to find them in our storage
            // Since pop removes them, we need a different approach
            return true;
        }
    };
}

describe('Integration Tests', function (): void {
    test('Job lifecycle from push to completion', function (): void {
        // Track whether the job was handled
        $capture = (object) ['handled' => false, 'message' => null];

        // Create a real job that tracks its execution
        $job = new class ('Hello, World!', $capture) extends Job
        {
            public function __construct(
                private string $message,
                private object $capture,
            ) {}

            public function handle(): void
            {
                $this->capture->handled = true;
                $this->capture->message = $this->message;
            }
        };

        // Create the queue, repository, config, and worker
        $queue = createInMemoryQueue();
        $failedRepository = createIntegrationFailedJobRepository();
        $config = createIntegrationQueueConfig();
        $worker = new Worker(
            $queue,
            new FailedJobHandler(
                $failedRepository,
                createIntegrationJobEnvelope(),
                new JobRunner(
                    createIntegrationNullContainer(),
                    createIntegrationJobEnvelope(),
                    new FakeEventDispatcher(),
                ),
                new FakeEventDispatcher(),
                new FakeClock(),
                logger: new FakeLogger(),
            ),
            $config,
            new JobRunner(createIntegrationNullContainer(), createIntegrationJobEnvelope(), new FakeEventDispatcher()),
            new RetryPolicy($config, new FakeClock()),
            clock: new FakeClock(),
            logger: new FakeLogger(),
            requestStateResetter: new RequestStateResetter(new Container()),
        );

        // 1. Push the job to the queue
        $jobId = $queue->push($job)->id;

        expect($jobId)->toBeString()
            ->and($job->id)->toBe($jobId)
            ->and($queue->size())->toBe(1);

        // 2. Verify job is in the queue

        // 3. Process the job via worker
        $worker->work(once: true);

        // 4. Verify job was handled
        expect($capture->handled)->toBeTrue()
            ->and($capture->message)->toBe('Hello, World!')
            ->and($queue->size())->toBe(0)
            ->and($failedRepository->count())->toBe(0);

        // 5. Verify queue is now empty

        // 6. Verify no failed jobs
    });

    test('Async observer queues and executes', function (): void {
        // Track observer execution
        $capture = (object) ['called' => false, 'event' => null];

        // Create mock observer
        $observer = new class ($capture)
        {
            public function __construct(
                private object $capture,
            ) {}

            public function handle(
                object $event,
            ): void {
                $this->capture->called = true;
                $this->capture->event = $event;
            }
        };

        // Create event
        $event = new stdClass();
        $event->type = 'user.created';
        $event->userId = 123;

        // Create AsyncObserverJob
        $job = new AsyncObserverJob(
            observerClass: $observer::class,
            eventData: serialize($event),
        );

        // Create queue and push the job
        $queue = createInMemoryQueue();

        $jobId = $queue->push($job)->id;

        expect($jobId)->toBeString()
            ->and($queue->size())->toBe(1);

        // Pop the job from the queue
        /** @var AsyncObserverJob $poppedJob */
        $poppedJob = $queue->pop();

        expect($poppedJob)->toBeInstanceOf(AsyncObserverJob::class);

        // Set up the container on the popped job (as Worker does) and execute
        $container = new readonly class ($observer) implements ContainerInterface
        {
            public function __construct(
                private object $observer,
            ) {}

            public function get(
                string $id,
            ): object {
                return $this->observer;
            }

            public function has(
                string $id,
            ): bool {
                return true;
            }

            public function bind(
                string $interface,
                string|Closure $implementation,
            ): void {}

            public function singleton(string $id): void {}

            public function instance(
                string $id,
                object $instance,
            ): void {}

            public function call(
                Closure $callable,
            ): mixed {
                return null;
            }

            public function resolvedInstances(
                ?string $interface = null,
            ): array {
                return [];
            }
        };

        $poppedJob->setContainer($container);
        $poppedJob->handle();

        // Verify observer was called with the correct event
        expect($capture->called)->toBeTrue()
            ->and($capture->event)->toBeInstanceOf(stdClass::class)
            ->and($capture->event->type)->toBe('user.created')
            ->and($capture->event->userId)->toBe(123)
            ->and($queue->size())->toBe(0);

        // Verify queue is empty
    });

    test(
        'it executes an #[Observer(async: true)] observer end-to-end when its queued job runs (dispatch pushes a job, worker processes it, observer\'s handler is invoked once)',
        function (): void {
            $capture = (object) ['callCount' => 0, 'event' => null];

            $observer = new class ($capture)
            {
                public function __construct(
                    private object $capture,
                ) {}

                public function handle(
                    object $event,
                ): void {
                    $this->capture->callCount++;
                    $this->capture->event = $event;
                }
            };

            $event = new stdClass();
            $event->type = 'user.signed_up';
            $event->userId = 99;

            $envelope = createIntegrationJobEnvelope();
            $container = new readonly class ($observer) implements ContainerInterface
            {
                public function __construct(
                    private object $observer,
                ) {}

                public function get(
                    string $id,
                ): object {
                    return $this->observer;
                }

                public function has(
                    string $id,
                ): bool {
                    return true;
                }

                public function bind(
                    string $interface,
                    string|Closure $implementation,
                ): void {}

                public function singleton(string $id): void {}

                public function instance(
                    string $id,
                    object $instance,
                ): void {}

                public function call(
                    Closure $callable,
                ): mixed {
                    return null;
                }

                public function resolvedInstances(
                    ?string $interface = null,
                ): array {
                    return [];
                }
            };

            // Simulate EventDispatcher: wraps serialized event and pushes the job
            $job = new AsyncObserverJob(
                observerClass: $observer::class,
                eventData: $envelope->wrap(serialize($event)),
            );

            $queue = createInMemoryQueue();
            $queue->push($job);

            $failedRepository = createIntegrationFailedJobRepository();
            $config = createIntegrationQueueConfig();

            // Worker holds envelope + container; injects both into popped AsyncObserverJob
            $worker = new Worker(
                $queue,
                new FailedJobHandler(
                    $failedRepository,
                    $envelope,
                    new JobRunner($container, $envelope, new FakeEventDispatcher()),
                    new FakeEventDispatcher(),
                    new FakeClock(),
                    logger: new FakeLogger(),
                ),
                $config,
                new JobRunner($container, $envelope, new FakeEventDispatcher()),
                new RetryPolicy($config, new FakeClock()),
                clock: new FakeClock(),
                logger: new FakeLogger(),
                requestStateResetter: new RequestStateResetter(new Container()),
            );
            $worker->work(once: true);

            expect($capture->callCount)->toBe(1)
                ->and($capture->event->type)->toBe('user.signed_up')
                ->and($capture->event->userId)->toBe(99);
        },
    );

    test(
        'it passes the original event payload to the observer (the event reconstructed from eventData equals the dispatched event)',
        function (): void {
            $capture = (object) ['event' => null];

            $observer = new class ($capture)
            {
                public function __construct(
                    private object $capture,
                ) {}

                public function handle(
                    object $event,
                ): void {
                    $this->capture->event = $event;
                }
            };

            $event = new stdClass();
            $event->id = 42;
            $event->name = 'payload-test';

            $envelope = createIntegrationJobEnvelope();
            $container = new readonly class ($observer) implements ContainerInterface
            {
                public function __construct(
                    private object $observer,
                ) {}

                public function get(
                    string $id,
                ): object {
                    return $this->observer;
                }

                public function has(
                    string $id,
                ): bool {
                    return true;
                }

                public function bind(
                    string $interface,
                    string|Closure $implementation,
                ): void {}

                public function singleton(string $id): void {}

                public function instance(
                    string $id,
                    object $instance,
                ): void {}

                public function call(
                    Closure $callable,
                ): mixed {
                    return null;
                }

                public function resolvedInstances(
                    ?string $interface = null,
                ): array {
                    return [];
                }
            };

            $job = new AsyncObserverJob(
                observerClass: $observer::class,
                eventData: $envelope->wrap(serialize($event)),
            );

            $queue = createInMemoryQueue();
            $queue->push($job);

            $failedRepository = createIntegrationFailedJobRepository();
            $config = createIntegrationQueueConfig();

            $worker = new Worker(
                $queue,
                new FailedJobHandler(
                    $failedRepository,
                    $envelope,
                    new JobRunner($container, $envelope, new FakeEventDispatcher()),
                    new FakeEventDispatcher(),
                    new FakeClock(),
                    logger: new FakeLogger(),
                ),
                $config,
                new JobRunner($container, $envelope, new FakeEventDispatcher()),
                new RetryPolicy($config, new FakeClock()),
                clock: new FakeClock(),
                logger: new FakeLogger(),
                requestStateResetter: new RequestStateResetter(new Container()),
            );
            $worker->work(once: true);

            expect($capture->event)->not->toBeNull()
                ->and($capture->event->id)->toBe(42)
                ->and($capture->event->name)->toBe('payload-test');
        },
    );

    test('CLI commands work with drivers', function (): void {
        // Track job execution
        $capture = (object) ['executed' => false];

        // Create a job that tracks execution
        $job = new class ($capture) extends Job
        {
            public function __construct(
                private object $capture,
            ) {}

            public function handle(): void
            {
                $this->capture->executed = true;
            }
        };

        // Set up components
        $queue = createInMemoryQueue();
        $failedRepository = createIntegrationFailedJobRepository();
        $config = createIntegrationQueueConfig(['queue.timeout' => 60]);
        $processControl = new FakeProcessControl();
        $worker = new Worker(
            $queue,
            new FailedJobHandler(
                $failedRepository,
                createIntegrationJobEnvelope(),
                new JobRunner(
                    createIntegrationNullContainer(),
                    createIntegrationJobEnvelope(),
                    new FakeEventDispatcher(),
                ),
                new FakeEventDispatcher(),
                new FakeClock(),
                logger: new FakeLogger(),
            ),
            $config,
            new JobRunner(createIntegrationNullContainer(), createIntegrationJobEnvelope(), new FakeEventDispatcher()),
            new RetryPolicy($config, new FakeClock()),
            processControl: $processControl,
            clock: new FakeClock(),
            logger: new FakeLogger(),
            requestStateResetter: new RequestStateResetter(new Container()),
        );

        // Push a job to the queue
        $queue->push($job);

        expect($queue->size())->toBe(1);

        // Create WorkCommand with our worker
        $workCommand = new WorkCommand($worker, $config, $processControl, new InMemoryRestartSignal());

        // Create output stream
        $stream = fopen('php://memory', 'r+');
        $output = new Output($stream);
        $input = new Input(['marko', 'queue:work', '--once']);

        // Execute the command
        $exitCode = $workCommand->execute($input, $output);

        // Verify command completed successfully
        expect($exitCode)->toBe(0)
            ->and($capture->executed)->toBeTrue()
            ->and($queue->size())->toBe(0);

        // Verify job was executed

        // Verify queue is now empty

        // Verify output contains expected message
        rewind($stream);
        $outputContent = stream_get_contents($stream);

        expect($outputContent)->toContain('Processing jobs from queue');
        fclose($stream);
    });

    test('Module bindings resolve correctly', function (): void {
        // Test that queue-sync module bindings are correct
        $syncModulePath = dirname(__DIR__, 3) . '/queue-sync/module.php';
        $syncModule = require $syncModulePath;

        expect($syncModule)->toBeArray()
            ->and($syncModule['bindings'])->toHaveKey(QueueInterface::class)
            ->and($syncModule['bindings'])->toHaveKey(FailedJobRepositoryInterface::class);

        // Verify the bindings can be instantiated
        $queueConfig = createIntegrationQueueConfig();

        expect($queueConfig)->toBeInstanceOf(QueueConfig::class)
            ->and($queueConfig->driver())->toBe('sync')
            ->and($queueConfig->queue())->toBe('default');

        // Verify SyncQueue implements QueueInterface
        $syncRunner = new JobRunner(
            createIntegrationNullContainer(),
            createIntegrationJobEnvelope(),
            new FakeEventDispatcher(),
        );
        $syncQueue = new SyncQueue(
            $syncRunner,
            new FailedJobHandler(
                new NullFailedJobRepository(),
                createIntegrationJobEnvelope(),
                $syncRunner,
                new FakeEventDispatcher(),
                new FakeClock(),
                logger: new FakeLogger(),
            ),
            createIntegrationQueueConfig(),
        );

        expect($syncQueue)->toBeInstanceOf(QueueInterface::class);

        // Verify NullFailedJobRepository implements FailedJobRepositoryInterface
        $nullRepository = new NullFailedJobRepository();

        expect($nullRepository)->toBeInstanceOf(FailedJobRepositoryInterface::class);

        // Verify Worker implements WorkerInterface
        $worker = new Worker(
            $syncQueue,
            new FailedJobHandler(
                $nullRepository,
                createIntegrationJobEnvelope(),
                new JobRunner(
                    createIntegrationNullContainer(),
                    createIntegrationJobEnvelope(),
                    new FakeEventDispatcher(),
                ),
                new FakeEventDispatcher(),
                new FakeClock(),
                logger: new FakeLogger(),
            ),
            $queueConfig,
            new JobRunner(createIntegrationNullContainer(), createIntegrationJobEnvelope(), new FakeEventDispatcher()),
            new RetryPolicy($queueConfig, new FakeClock()),
            clock: new FakeClock(),
            logger: new FakeLogger(),
            requestStateResetter: new RequestStateResetter(new Container()),
        );

        expect($worker)->toBeInstanceOf(WorkerInterface::class);

        // Test that the complete system can be wired together
        $capture = (object) ['handled' => false];

        $job = new class ($capture) extends Job
        {
            public function __construct(
                private object $capture,
            ) {}

            public function handle(): void
            {
                $this->capture->handled = true;
            }
        };

        // Push job through SyncQueue (executes immediately)
        $result = $syncQueue->push($job);

        expect($result->id)->toBeString()
            ->and($capture->handled)->toBeTrue(); // SyncQueue executes immediately
    });
});
