<?php

declare(strict_types=1);

use Marko\Cache\Contracts\LockFactoryInterface;
use Marko\Core\Application;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\RequestStateResetter;
use Marko\Queue\AsyncObserverJob;
use Marko\Queue\Command\WorkCommand;
use Marko\Queue\Exceptions\QueueException;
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
use Marko\Queue\Tests\Fixtures\EncryptionConfigs;
use Marko\Queue\Tests\Fixtures\FakeProcessControl;
use Marko\Queue\Tests\Fixtures\InMemoryRestartSignal;
use Marko\Queue\UniqueJobInterface;
use Marko\Queue\UniqueJobLocks;
use Marko\Queue\UniqueUntil;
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
    return new JobEnvelope(
        EncryptionConfigs::create(key: $key),
    );
}

function createIntegrationObserverContainer(
    object $observer,
    JobEnvelope $envelope,
): Container {
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(JobEnvelope::class, $envelope);
    $container->instance($observer::class, $observer);

    return $container;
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
                private readonly string $message,
                private readonly object $capture,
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
                    new Container(),
                    new FakeEventDispatcher(),
                ),
                new FakeEventDispatcher(),
                new FakeClock(),
                logger: new FakeLogger(),
            ),
            $config,
            new JobRunner(new Container(), new FakeEventDispatcher()),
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
        $observer = new readonly class ($capture)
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

        // Create AsyncObserverJob with signed event data, as the dispatcher does
        $envelope = createIntegrationJobEnvelope();
        $job = new AsyncObserverJob(
            observerClass: $observer::class,
            eventData: $envelope->wrap(serialize($event)),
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

        // Run the popped job with the container and the envelope (as the runner does)
        $container = createIntegrationObserverContainer($observer, $envelope);

        $poppedJob->handle($container, $envelope);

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

            $observer = new readonly class ($capture)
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
            $container = createIntegrationObserverContainer($observer, $envelope);

            // Simulate EventDispatcher: wraps serialized event and pushes the job
            $job = new AsyncObserverJob(
                observerClass: $observer::class,
                eventData: $envelope->wrap(serialize($event)),
            );

            $queue = createInMemoryQueue();
            $queue->push($job);

            $failedRepository = createIntegrationFailedJobRepository();
            $config = createIntegrationQueueConfig();

            // The runner's container passes itself and the envelope to handle()
            $worker = new Worker(
                $queue,
                new FailedJobHandler(
                    $failedRepository,
                    $envelope,
                    new JobRunner($container, new FakeEventDispatcher()),
                    new FakeEventDispatcher(),
                    new FakeClock(),
                    logger: new FakeLogger(),
                ),
                $config,
                new JobRunner($container, new FakeEventDispatcher()),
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

            $observer = new readonly class ($capture)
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
            $container = createIntegrationObserverContainer($observer, $envelope);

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
                    new JobRunner($container, new FakeEventDispatcher()),
                    new FakeEventDispatcher(),
                    new FakeClock(),
                    logger: new FakeLogger(),
                ),
                $config,
                new JobRunner($container, new FakeEventDispatcher()),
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
                private readonly object $capture,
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
                    new Container(),
                    new FakeEventDispatcher(),
                ),
                new FakeEventDispatcher(),
                new FakeClock(),
                logger: new FakeLogger(),
            ),
            $config,
            new JobRunner(new Container(), new FakeEventDispatcher()),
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
            ->and($queueConfig->queue())->toBe('default');

        // Verify SyncQueue implements QueueInterface
        $syncRunner = new JobRunner(
            new Container(),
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
                    new Container(),
                    new FakeEventDispatcher(),
                ),
                new FakeEventDispatcher(),
                new FakeClock(),
                logger: new FakeLogger(),
            ),
            $queueConfig,
            new JobRunner(new Container(), new FakeEventDispatcher()),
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
                private readonly object $capture,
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

const ORDERED_QUEUE_PACKAGES = [
    'core',
    'config',
    'clock',
    'log',
    'encryption',
    'cache',
    'cache-array',
    'queue',
];

const ORDERED_QUEUE_ENV_KEYS = [
    'APP_ENV',
    'MARKO_ENV',
    'DISCOVERY_CACHE_ENABLED',
    'DISCOVERY_CACHE_PATH',
];

/**
 * What the app's push plugin saw, and whether it throws.
 */
class OrderedQueueAppPluginLog
{
    /** @var list<array{job: class-string, lockOwner: ?string}> */
    public static array $seen = [];

    public static bool $throws = false;
}

class OrderedQueueUniqueJob extends Job implements UniqueJobInterface
{
    public function handle(): void {}

    public function uniqueId(): string
    {
        return 'ordered';
    }

    public function uniqueFor(): Duration
    {
        return Duration::fromSeconds(60);
    }

    public function uniqueUntil(): UniqueUntil
    {
        return UniqueUntil::Processed;
    }
}

class OrderedQueueNoHandleJob extends Job {}

/**
 * Boot a temporary project whose vendor/marko/* link to this monorepo. Its app module binds the in-memory
 * queue and has a plugin, named by no list, on push().
 */
function orderedQueueBoot(
    object $test,
): QueueInterface {
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $base = sys_get_temp_dir() . "/marko-ordered-queue-$id";
    $namespace = "OrderedQueue$id";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach (ORDERED_QUEUE_PACKAGES as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ], JSON_THROW_ON_ERROR));
    file_put_contents("$base/app/shop/module.php", <<<'MODULE'
        <?php

        declare(strict_types=1);

        use Marko\Queue\QueueInterface;
        use Marko\Queue\Tests\Fixtures\InMemoryQueue;

        return ['bindings' => [QueueInterface::class => InMemoryQueue::class]];
        MODULE);
    file_put_contents("$base/app/shop/src/AuditPushPlugin.php", <<<CLASS
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\Core\Attributes\Before;
        use Marko\Core\Attributes\Plugin;
        use Marko\Queue\JobInterface;
        use Marko\Queue\QueueInterface;
        use Marko\Queue\UniqueJobInterface;
        use OrderedQueueAppPluginLog;
        use RuntimeException;
        use Time\Duration;

        #[Plugin(target: QueueInterface::class)]
        class AuditPushPlugin
        {
            #[Before(method: 'push')]
            public function beforePush(
                JobInterface \$job,
                ?string \$queue = null,
            ): null {
                return \$this->audit(\$job);
            }

            #[Before(method: 'later')]
            public function beforeLater(
                Duration \$delay,
                JobInterface \$job,
                ?string \$queue = null,
            ): null {
                return \$this->audit(\$job);
            }

            private function audit(
                JobInterface \$job,
            ): null {
                OrderedQueueAppPluginLog::\$seen[] = [
                    'job' => \$job::class,
                    'lockOwner' => \$job instanceof UniqueJobInterface ? \$job->uniqueLockOwner : null,
                ];

                if (OrderedQueueAppPluginLog::\$throws) {
                    throw new RuntimeException('The app refuses this job');
                }

                return null;
            }
        }
        CLASS);

    $test->base = $base;
    $test->app = Application::boot($base);

    return $test->app->container->get(QueueInterface::class);
}

/**
 * Delete a project built by orderedQueueBoot(). Symlinks are unlinked, never followed.
 */
function orderedQueueCleanup(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $item) {
        orderedQueueCleanup("$path/$item");
    }

    rmdir($path);
}

describe('Queue push plugin order on a booted app', function (): void {
    beforeEach(function (): void {
        $this->base = null;
        $this->app = null;
        $this->savedEnv = [];
        OrderedQueueAppPluginLog::$seen = [];
        OrderedQueueAppPluginLog::$throws = false;

        foreach (ORDERED_QUEUE_ENV_KEYS as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        if ($this->base !== null) {
            orderedQueueCleanup($this->base);
        }

        foreach ($this->savedEnv as $key => [$env, $process]) {
            unset($_ENV[$key]);
            putenv($key);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($process !== false) {
                putenv("$key=$process");
            }
        }
    });

    it('runs an app plugin on push after the job check and before the unique job lock', function (): void {
        $queue = orderedQueueBoot($this);
        $job = new OrderedQueueUniqueJob();

        expect(fn () => $queue->push(new OrderedQueueNoHandleJob()))->toThrow(QueueException::class)
            ->and(OrderedQueueAppPluginLog::$seen)->toBeEmpty()
            ->and($queue->push($job)->pushed)->toBeTrue()
            ->and(OrderedQueueAppPluginLog::$seen)->toBe([
                ['job' => OrderedQueueUniqueJob::class, 'lockOwner' => null],
            ])
            ->and($job->uniqueLockOwner)->not->toBeNull();
    });

    it('does not take the unique job lock when an app plugin on push throws', function (): void {
        $queue = orderedQueueBoot($this);
        $job = new OrderedQueueUniqueJob();
        OrderedQueueAppPluginLog::$throws = true;

        expect(fn () => $queue->push($job))->toThrow(RuntimeException::class, 'The app refuses this job');

        $lock = $this->app->container->get(LockFactoryInterface::class)->create(
            new UniqueJobLocks($this->app->container)->lockName($job),
            Duration::fromSeconds(1),
        );

        expect($lock->acquire())->toBeTrue()
            ->and($queue->size())->toBe(0);
    });

    it('applies the same order to later', function (): void {
        $queue = orderedQueueBoot($this);
        $delay = Duration::fromSeconds(30);
        $job = new OrderedQueueUniqueJob();

        expect(fn () => $queue->later($delay, new OrderedQueueNoHandleJob()))->toThrow(QueueException::class)
            ->and(OrderedQueueAppPluginLog::$seen)->toBeEmpty()
            ->and($queue->later($delay, $job)->pushed)->toBeTrue()
            ->and(OrderedQueueAppPluginLog::$seen)->toBe([
                ['job' => OrderedQueueUniqueJob::class, 'lockOwner' => null],
            ])
            ->and($job->uniqueLockOwner)->not->toBeNull();
    });
});
