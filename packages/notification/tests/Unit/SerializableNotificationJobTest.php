<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\RequestStateResetter;
use Marko\Core\Support\ErrorCapture;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Mail\Message;
use Marko\Notification\Contracts\ChannelInterface;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;
use Marko\Notification\Job\SendNotificationJob;
use Marko\Notification\NotificationManager;
use Marko\Notification\NotificationSender;
use Marko\Notification\Tests\Fixtures\StoredNotificationJobPayloads;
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
use Marko\Queue\Worker;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeLogger;
use Time\Duration;

class TestNotifiable implements NotifiableInterface
{
    public function routeNotificationFor(
        string $channel,
    ): string {
        return 'test@example.com';
    }

    public function getNotifiableId(): int
    {
        return 1;
    }

    public function getNotifiableType(): string
    {
        return self::class;
    }
}

class TestNotification implements NotificationInterface
{
    /** @return array<string> */
    public function channels(
        NotifiableInterface $notifiable,
    ): array {
        return ['mail'];
    }

    public function toMail(
        NotifiableInterface $notifiable,
    ): Message {
        return new Message();
    }

    /** @return array<string, mixed> */
    public function toDatabase(
        NotifiableInterface $notifiable,
    ): array {
        return [];
    }
}

function createNotificationTestEnvelope(): JobEnvelope
{
    return new JobEnvelope(
        new EncryptionConfig(
            new FakeConfigRepository(['encryption.key' => 'notification-test-key', 'encryption.previous_keys' => []]),
        ),
    );
}

function createNotificationTestQueueConfig(): QueueConfig
{
    return new QueueConfig(new FakeConfigRepository([
        'queue.driver' => 'sync',
        'queue.queue' => 'default',
        'queue.retry_after' => 90,
        'queue.max_attempts' => 3,
    ]));
}

function createNotificationTestFailedJobRepository(): FailedJobRepositoryInterface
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

        /** @return array<FailedJob> */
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

describe('SendNotificationJob serialization', function (): void {
    it('serializes and unserializes a SendNotificationJob without error', function (): void {
        $notifiable = new TestNotifiable();
        $notification = new TestNotification();

        $job = new SendNotificationJob($notifiable, $notification);

        $serialized = $job->serialize();
        $unserialized = Job::unserialize($serialized);

        expect($unserialized)->toBeInstanceOf(SendNotificationJob::class);
    });

    it(
        'sends the notification to the notifiables when an unserialized SendNotificationJob is handled',
        function (): void {
            $notifiable = new TestNotifiable();
            $notification = new TestNotification();

            $job = new SendNotificationJob($notifiable, $notification);

            $serialized = $job->serialize();
            /** @var SendNotificationJob $unserialized */
            $unserialized = Job::unserialize($serialized);

            $sentNotifications = [];
            $channel = new class ($sentNotifications) implements ChannelInterface
            {
                /** @param array<array{notifiable: NotifiableInterface, notification: NotificationInterface}> $sentNotifications */
                public function __construct(
                    /** @noinspection PhpPropertyOnlyWrittenInspection - Reference property used to track sent */
                    private array &$sentNotifications,
                ) {}

                public function send(
                    NotifiableInterface $notifiable,
                    NotificationInterface $notification,
                ): void {
                    $this->sentNotifications[] = compact('notifiable', 'notification');
                }
            };

            $manager = new NotificationManager();
            $manager->register('mail', $channel);
            $sender = new NotificationSender($manager);

            $container = new Container();
            $container->instance(NotificationSender::class, $sender);

            $container->call($unserialized->handle(...));

            expect($sentNotifications)->toHaveCount(1)
                ->and($sentNotifications[0]['notifiable'])->toBeInstanceOf(TestNotifiable::class);
        },
    );

    it('holds only serializable data and no live service instances on either job', function (): void {
        $notifiable = new TestNotifiable();
        $notification = new TestNotification();

        $job = new SendNotificationJob($notifiable, $notification);

        // Serialization must succeed (no closures, PDO, or live service objects)
        $serialized = serialize($job);
        $unserialized = unserialize($serialized);

        expect($unserialized)->toBeInstanceOf(SendNotificationJob::class);
    });

    it(
        'gets its NotificationSender from the container when the Worker runs it',
        function (): void {
            $notifiable = new TestNotifiable();
            $notification = new TestNotification();

            $job = new SendNotificationJob($notifiable, $notification);
            $job->setId('notification-job-1');

            $sentNotifications = [];
            $channel = new class ($sentNotifications) implements ChannelInterface
            {
                /** @param array<array{notifiable: NotifiableInterface, notification: NotificationInterface}> $sentNotifications */
                public function __construct(
                    /** @noinspection PhpPropertyOnlyWrittenInspection - Reference property used to track sent */
                    private array &$sentNotifications,
                ) {}

                public function send(
                    NotifiableInterface $notifiable,
                    NotificationInterface $notification,
                ): void {
                    $this->sentNotifications[] = compact('notifiable', 'notification');
                }
            };

            $manager = new NotificationManager();
            $manager->register('mail', $channel);
            $sender = new NotificationSender($manager);

            $workerQueue = new class ($job) implements QueueInterface
            {
                private bool $popped = false;

                public function __construct(
                    private readonly JobInterface $job,
                ) {}

                public function push(
                    JobInterface $job,
                    ?string $queue = null,
                ): PushResult {
                    return PushResult::pushed('notification-job-1');
                }

                public function later(
                    Duration $delay,
                    JobInterface $job,
                    ?string $queue = null,
                ): PushResult {
                    return PushResult::pushed('notification-job-1');
                }

                public function pop(
                    ?string $queue = null,
                    bool $block = false,
                ): ?JobInterface {
                    if ($this->popped) {
                        return null;
                    }
                    $this->popped = true;

                    return $this->job;
                }

                public function size(
                    ?string $queue = null,
                ): int {
                    return 0;
                }

                public function clear(
                    ?string $queue = null,
                ): int {
                    return 0;
                }

                public function delete(
                    string $jobId,
                ): bool {
                    return true;
                }

                public function release(
                    JobInterface $job,
                    ?Duration $delay = null,
                ): bool {
                    return true;
                }
            };

            $container = new Container();
            $container->instance(NotificationSender::class, $sender);

            $envelope = createNotificationTestEnvelope();
            $failedRepository = createNotificationTestFailedJobRepository();
            $queueConfig = createNotificationTestQueueConfig();

            // Drive through Worker::work(): the JobRunner resolves handle()'s NotificationSender from the container
            $worker = new Worker(
                $workerQueue,
                new FailedJobHandler(
                    $failedRepository,
                    $envelope,
                    new JobRunner($container, new FakeEventDispatcher()),
                    new FakeEventDispatcher(),
                    new FakeClock(),
                    logger: new FakeLogger(),
                ),
                $queueConfig,
                new JobRunner($container, new FakeEventDispatcher()),
                new RetryPolicy($queueConfig, new FakeClock()),
                clock: new FakeClock(),
                logger: new FakeLogger(),
                requestStateResetter: new RequestStateResetter(new Container()),
            );
            $worker->work(once: true);

            // The notification was sent, proving the Worker's JobRunner resolved the sender for handle()
            expect($sentNotifications)->toHaveCount(1)
                    ->and($sentNotifications[0]['notifiable'])->toBeInstanceOf(TestNotifiable::class);
        },
    );
});

/**
 * Pops the given jobs in order and records which job IDs the worker deleted.
 */
class NotificationFinalFailureQueue implements QueueInterface
{
    /** @var list<string> */
    public array $deleted = [];

    /**
     * @param list<JobInterface> $jobs
     */
    public function __construct(
        private array $jobs,
    ) {}

    public function push(
        JobInterface $job,
        ?string $queue = null,
    ): PushResult {
        return PushResult::pushed('unused');
    }

    public function later(
        Duration $delay,
        JobInterface $job,
        ?string $queue = null,
    ): PushResult {
        return PushResult::pushed('unused');
    }

    public function pop(
        ?string $queue = null,
        bool $block = false,
    ): ?JobInterface {
        return array_shift($this->jobs);
    }

    public function size(
        ?string $queue = null,
    ): int {
        return count($this->jobs);
    }

    public function clear(
        ?string $queue = null,
    ): int {
        return 0;
    }

    public function delete(
        string $jobId,
    ): bool {
        $this->deleted[] = $jobId;

        return true;
    }

    public function release(
        JobInterface $job,
        ?Duration $delay = null,
    ): bool {
        return true;
    }
}

/**
 * Stops the worker when it runs, so a test can prove the worker survived the jobs before it.
 */
class NotificationStopWorkerJob extends Job
{
    public ?Worker $worker = null;

    public function handle(): void
    {
        $this->worker?->stop();
    }
}

/**
 * A container whose NotificationSender cannot be built.
 */
function createNotificationContainerWithoutSender(): Container
{
    $container = new Container();
    $container->bind(
        NotificationSender::class,
        fn (): never => throw new RuntimeException('Notification sender unavailable: ' . NotificationSender::class),
    );

    return $container;
}

describe('SendNotificationJob final failure', function (): void {
    it(
        'stores a SendNotificationJob that fails for the last time in the failed-job repository and keeps the worker running',
        function (): void {
            $job = new SendNotificationJob(new TestNotifiable(), new TestNotification());
            $job->setId('notification-final-failure');
            // queue.max_attempts is 3: this run is the job's last attempt
            $job->incrementAttempts();
            $job->incrementAttempts();

            $stopJob = new NotificationStopWorkerJob();
            $stopJob->setId('stop-worker');

            $queue = new NotificationFinalFailureQueue([$job, $stopJob]);
            $failedRepository = createNotificationTestFailedJobRepository();

            $worker = new Worker(
                $queue,
                new FailedJobHandler(
                    $failedRepository,
                    createNotificationTestEnvelope(),
                    new JobRunner(
                        createNotificationContainerWithoutSender(),
                        new FakeEventDispatcher(),
                    ),
                    new FakeEventDispatcher(),
                    new FakeClock(),
                    logger: new FakeLogger(),
                ),
                createNotificationTestQueueConfig(),
                new JobRunner(
                    createNotificationContainerWithoutSender(),
                    new FakeEventDispatcher(),
                ),
                new RetryPolicy(createNotificationTestQueueConfig(), new FakeClock()),
                clock: new FakeClock(),
                logger: new FakeLogger(),
                requestStateResetter: new RequestStateResetter(new Container()),
            );
            $stopJob->worker = $worker;

            $worker->work();

            $failedJob = $failedRepository->find('notification-final-failure');
            $stored = Job::unserialize(createNotificationTestEnvelope()->verifyAndUnwrap($failedJob->payload));

            expect($failedJob->exception)->toContain('Notification sender unavailable')
                ->and($stored)->toBeInstanceOf(SendNotificationJob::class)
                ->and($queue->deleted)->toBe(['notification-final-failure', 'stop-worker']);
        },
    );
});

describe('SendNotificationJob stored by 0.16', function (): void {
    it('loads and runs a notification job stored by 0.16 without a notice', function (): void {
        $envelope = new JobEnvelope(new EncryptionConfig(new FakeConfigRepository([
            'encryption.key' => StoredNotificationJobPayloads::ENCRYPTION_KEY,
            'encryption.previous_keys' => [],
        ])));

        $reason = null;
        /** @var SendNotificationJob $job */
        $job = ErrorCapture::run(
            $reason,
            fn (): Job => Job::unserialize($envelope->verifyAndUnwrap(StoredNotificationJobPayloads::STORED)),
        );

        $delivered = [];
        $manager = new NotificationManager();
        $manager->register('mail', new class ($delivered) implements ChannelInterface
        {
            /** @param array<array{notifiable: NotifiableInterface, notification: NotificationInterface}> $delivered */
            public function __construct(
                /** @noinspection PhpPropertyOnlyWrittenInspection - Reference property used to track sent */
                private array &$delivered,
            ) {}

            public function send(
                NotifiableInterface $notifiable,
                NotificationInterface $notification,
            ): void {
                $this->delivered[] = compact('notifiable', 'notification');
            }
        });
        $container = new Container();
        $container->instance(NotificationSender::class, new NotificationSender($manager));

        new JobRunner($container, new FakeEventDispatcher())->run($job, 'default');

        expect($reason)->toBeNull()
            ->and($job)->toBeInstanceOf(SendNotificationJob::class)
            ->and($job->id)->toBe(StoredNotificationJobPayloads::ID)
            ->and($delivered)->toHaveCount(2)
            ->and($delivered[0]['notifiable']->id)->toBe(1)
            ->and($delivered[1]['notifiable']->id)->toBe(2)
            ->and($delivered[0]['notification']->text)->toBe('Your order shipped');
    });
});

describe('SendNotificationJob stored before jobs had a channel', function (): void {
    it('loads, runs and retries a notification job stored before jobs had a channel', function (): void {
        $envelope = new JobEnvelope(new EncryptionConfig(new FakeConfigRepository([
            'encryption.key' => StoredNotificationJobPayloads::ENCRYPTION_KEY,
            'encryption.previous_keys' => [],
        ])));

        $reason = null;
        /** @var SendNotificationJob $job */
        $job = ErrorCapture::run(
            $reason,
            fn (): Job => Job::unserialize(
                $envelope->verifyAndUnwrap(StoredNotificationJobPayloads::STORED_WITHOUT_CHANNEL),
            ),
        );

        $delivered = [];
        $manager = new NotificationManager();
        $manager->register('mail', new class ($delivered) implements ChannelInterface
        {
            /** @param array<int> $delivered */
            public function __construct(
                /** @noinspection PhpPropertyOnlyWrittenInspection - Reference property used to track sent */
                private array &$delivered,
            ) {}

            public function send(
                NotifiableInterface $notifiable,
                NotificationInterface $notification,
            ): void {
                $this->delivered[] = $notifiable->getNotifiableId();
            }
        });
        $container = new Container();
        $container->instance(NotificationSender::class, new NotificationSender($manager));
        $runner = new JobRunner($container, new FakeEventDispatcher());

        $runner->run($job, 'default');
        $runner->run(Job::unserialize($job->serialize()), 'default');

        expect($reason)->toBeNull()
            ->and($job)->toBeInstanceOf(SendNotificationJob::class)
            ->and($job->id)->toBe(StoredNotificationJobPayloads::ID)
            ->and($delivered)->toBe([1, 2, 1, 2]);
    });
});
