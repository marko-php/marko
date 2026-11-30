<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Event\Event;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Log\LogLevel;
use Marko\Queue\ContainerAwareJobInterface;
use Marko\Queue\Event\JobFailedEvent;
use Marko\Queue\Exceptions\FailedJobNotStoredException;
use Marko\Queue\Exceptions\QueueException;
use Marko\Queue\FailableJobInterface;
use Marko\Queue\FailedJob;
use Marko\Queue\FailedJobHandler;
use Marko\Queue\FailedJobHandlerInterface;
use Marko\Queue\FailedJobRepositoryInterface;
use Marko\Queue\Job;
use Marko\Queue\JobEnvelope;
use Marko\Queue\JobRunner;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeLogger;

function failedJobTraceWithIni(
    string $ignoreArgs,
    callable $callback,
): mixed {
    $originalIgnoreArgs = ini_set('zend.exception_ignore_args', $ignoreArgs);
    $originalMaxLength = ini_set('zend.exception_string_param_max_len', '15');

    try {
        return $callback();
    } finally {
        ini_set('zend.exception_ignore_args', (string) $originalIgnoreArgs);
        ini_set('zend.exception_string_param_max_len', (string) $originalMaxLength);
    }
}

function failedJobTraceThrowable(
    string $password,
): RuntimeException {
    try {
        failedJobTraceThrowWith($password);
    } catch (RuntimeException $exception) {
        return $exception;
    }
}

function failedJobTraceThrowWith(
    string $password,
): never {
    throw new RuntimeException('boom');
}

function failedJobTraceMaskedThrowable(
    #[SensitiveParameter] string $secret,
    string $plain,
): RuntimeException {
    try {
        failedJobTraceThrowMasked($secret, $plain);
    } catch (RuntimeException $exception) {
        return $exception;
    }
}

function failedJobTraceThrowMasked(
    #[SensitiveParameter] string $secret,
    string $plain,
): never {
    throw new RuntimeException('boom');
}

function createFailedJobHandlerEnvelope(): JobEnvelope
{
    return new JobEnvelope(new EncryptionConfig(new FakeConfigRepository(['encryption.key' => 'failed-handler-key'])));
}

/**
 * Failed-job repository that keeps stored jobs in memory and appends 'store:<id>' to a shared log.
 */
class LoggingFailedJobRepository implements FailedJobRepositoryInterface
{
    /** @var array<string, FailedJob> */
    public array $stored = [];

    /**
     * @param ArrayObject<int, string> $log
     */
    public function __construct(
        private readonly ArrayObject $log = new ArrayObject(),
    ) {}

    public function store(
        FailedJob $failedJob,
    ): void {
        $this->log[] = 'store:' . $failedJob->id;
        $this->stored[$failedJob->id] = $failedJob;
    }

    public function all(): array
    {
        return array_values($this->stored);
    }

    public function find(
        string $id,
    ): ?FailedJob {
        return $this->stored[$id] ?? null;
    }

    public function delete(
        string $id,
    ): bool {
        unset($this->stored[$id]);

        return true;
    }

    public function clear(): int
    {
        $count = count($this->stored);
        $this->stored = [];

        return $count;
    }

    public function count(): int
    {
        return count($this->stored);
    }
}

/**
 * Event dispatcher that appends the class of each event to a shared log.
 */
class LoggingEventDispatcher implements EventDispatcherInterface
{
    /** @var list<Event> */
    public array $events = [];

    /**
     * @param ArrayObject<int, string> $log
     */
    public function __construct(
        private readonly ArrayObject $log = new ArrayObject(),
    ) {}

    public function dispatch(
        Event $event,
    ): void {
        $this->log[] = 'event:' . $event::class;
        $this->events[] = $event;
    }
}

class HandlerFailableJob extends Job implements FailableJobInterface
{
    /** @var list<Throwable> */
    public array $failedWith = [];

    /**
     * @param ArrayObject<int, string>|null $log
     */
    public function __construct(
        private readonly ?ArrayObject $log = null,
        private readonly bool $failedThrows = false,
    ) {}

    public function handle(): void {}

    public function failed(
        Throwable $exception,
    ): void {
        $this->log?->append('failed:' . $exception->getMessage());
        $this->failedWith[] = $exception;

        if ($this->failedThrows) {
            throw new LogicException('cleanup broke');
        }
    }
}

/**
 * Failable job that records what the logger held at the moment failed() ran.
 */
class HandlerLoggerProbeJob extends Job implements FailableJobInterface
{
    /** @var list<array<string, mixed>> */
    public array $loggedBeforeFailed = [];

    public function __construct(
        private readonly FakeLogger $logger,
    ) {}

    public function handle(): void {}

    public function failed(
        Throwable $exception,
    ): void {
        $this->loggedBeforeFailed = $this->logger->entries;
    }
}

class HandlerContainerAwareFailableJob extends Job implements ContainerAwareJobInterface, FailableJobInterface
{
    private ?ContainerInterface $container = null;

    public ?object $resolvedInFailed = null;

    public function setContainer(
        ContainerInterface $container,
    ): void {
        $this->container = $container;
    }

    public function setJobEnvelope(JobEnvelope $jobEnvelope): void {}

    public function releaseContainer(): void
    {
        $this->container = null;
    }

    public function handle(): void {}

    public function failed(
        Throwable $exception,
    ): void {
        $this->resolvedInFailed = $this->container?->get(HandlerCleanupService::class);
    }
}

class HandlerCleanupService {}

/**
 * @return array{
 *     handler: FailedJobHandler,
 *     repository: LoggingFailedJobRepository,
 *     events: LoggingEventDispatcher,
 *     logger: FakeLogger,
 * }
 */
function createLoggingFailedJobHandler(
    ArrayObject $log = new ArrayObject(),
    ContainerInterface $container = new Container(),
    ?LoggingFailedJobRepository $repository = null,
): array {
    $repository ??= new LoggingFailedJobRepository($log);
    $events = new LoggingEventDispatcher($log);
    $envelope = createFailedJobHandlerEnvelope();
    $logger = new FakeLogger();
    $handler = new FailedJobHandler(
        $repository,
        $envelope,
        new JobRunner($container, $envelope, new FakeEventDispatcher()),
        $events,
        new FakeClock('2026-10-31 09:30:00'),
        $logger,
    );

    return ['handler' => $handler, 'repository' => $repository, 'events' => $events, 'logger' => $logger];
}

describe('FailedJobHandler', function (): void {
    it('implements FailedJobHandlerInterface', function (): void {
        expect(createLoggingFailedJobHandler()['handler'])->toBeInstanceOf(FailedJobHandlerInterface::class);
    });

    it('stores the job, calls failed(), then dispatches JobFailedEvent, in that order', function (): void {
        $log = new ArrayObject();
        ['handler' => $handler] = createLoggingFailedJobHandler($log);
        $job = new HandlerFailableJob($log);
        $job->setId('job-1');

        $handler->handle($job, 'emails', new RuntimeException('boom'));

        expect($log->getArrayCopy())->toBe([
            'store:job-1',
            'failed:boom',
            'event:' . JobFailedEvent::class,
        ]);
    });

    it('stores the failed job with its queue, signed payload, exception and the clock time', function (): void {
        ['handler' => $handler, 'repository' => $repository] = createLoggingFailedJobHandler();
        $job = new HandlerFailableJob();
        $job->setId('job-1');

        $handler->handle($job, 'emails', new RuntimeException('boom'), "\n\nextra note");

        $stored = $repository->find('job-1');

        expect($stored)->not->toBeNull()
            ->and($stored->queue)->toBe('emails')
            ->and($stored->exception)->toStartWith("boom\n#0 ")
            ->and($stored->exception)->toEndWith("\n\nextra note")
            ->and($stored->failedAt->format('Y-m-d H:i:s'))->toBe('2026-10-31 09:30:00')
            ->and(unserialize(createFailedJobHandlerEnvelope()->verifyAndUnwrap($stored->payload)))
            ->toBeInstanceOf(HandlerFailableJob::class);
    });

    it('stores failed job trace arguments when php.ini allows them', function (): void {
        ['handler' => $handler, 'repository' => $repository] = createLoggingFailedJobHandler();
        $job = new HandlerFailableJob();
        $job->setId('job-trace');

        $trace = failedJobTraceWithIni('0', function () use ($handler, $job): string {
            $exception = failedJobTraceThrowable('plain-arg-0815');
            $handler->handle($job, 'default', $exception);

            return "boom\n" . $exception->getTraceAsString();
        });

        expect($trace)->toContain("'plain-arg-0815'")
            ->and($repository->find('job-trace')->exception)->toBe($trace);
    });

    it('masks a SensitiveParameter argument in a stored failed job trace', function (): void {
        ['handler' => $handler, 'repository' => $repository] = createLoggingFailedJobHandler();
        $job = new HandlerFailableJob();
        $job->setId('job-masked');

        failedJobTraceWithIni('0', function () use ($handler, $job): void {
            $handler->handle($job, 'default', failedJobTraceMaskedThrowable('sens-pw-4711', 'plain-arg-0815'));
        });

        expect($repository->find('job-masked')->exception)
            ->toContain("'plain-arg-0815'")
            ->toContain('Object(SensitiveParameterValue)')
            ->not->toContain('sens-pw-4711');
    });

    it('stores no failed job trace arguments when zend.exception_ignore_args is on', function (): void {
        ['handler' => $handler, 'repository' => $repository] = createLoggingFailedJobHandler();
        $job = new HandlerFailableJob();
        $job->setId('job-no-args');

        failedJobTraceWithIni('1', function () use ($handler, $job): void {
            $handler->handle($job, 'default', failedJobTraceThrowable('plain-arg-0815'));
        });

        expect($repository->find('job-no-args')->exception)
            ->toContain('failedJobTraceThrowWith()')
            ->not->toContain('plain-arg-0815');
    });

    it('dispatches JobFailedEvent with the job, its class and id, the queue and the exception', function (): void {
        ['handler' => $handler, 'events' => $events] = createLoggingFailedJobHandler();
        $job = new HandlerFailableJob();
        $job->setId('job-1');
        $exception = new RuntimeException('boom');

        $handler->handle($job, 'emails', $exception);

        expect($events->events)->toHaveCount(1);

        $event = $events->events[0];

        expect($event)->toBeInstanceOf(JobFailedEvent::class)
            ->and($event->job)->toBe($job)
            ->and($event->jobClass)->toBe(HandlerFailableJob::class)
            ->and($event->jobId)->toBe('job-1')
            ->and($event->queue)->toBe('emails')
            ->and($event->exception)->toBe($exception);
    });

    it('stores and dispatches the event for a job that does not implement FailableJobInterface', function (): void {
        ['handler' => $handler, 'repository' => $repository, 'events' => $events] = createLoggingFailedJobHandler();
        $job = new class () extends Job
        {
            public function handle(): void {}
        };
        $job->setId('plain');

        $handler->handle($job, 'default', new RuntimeException('boom'));

        expect($repository->find('plain'))->not->toBeNull()
            ->and($events->events)->toHaveCount(1);
    });

    it(
        'logs a throwing failed() with the job class and id, still dispatches the event, and returns',
        function (): void {
            [
                'handler' => $handler,
                'events' => $events,
                'repository' => $repository,
                'logger' => $logger,
            ] = createLoggingFailedJobHandler();
            $job = new HandlerFailableJob(failedThrows: true);
            $job->setId('job-9');

            $handler->handle($job, 'default', new RuntimeException('boom'));

            $errors = $logger->entriesForLevel(LogLevel::Error);
            $logged = $errors[1]['message'] ?? '';

            expect($errors)->toHaveCount(2)
                ->and($errors[0]['message'])->toContain('failed on queue default: RuntimeException: boom')
                ->and($logged)->toContain('HandlerFailableJob')
                ->and($logged)->toContain('job-9')
                ->and($logged)->toContain('LogicException: cleanup broke')
                ->and($events->events)->toHaveCount(1)
                ->and($repository->find('job-9'))->not->toBeNull();
        },
    );

    it('logs the original exception with the job class, id and queue when a job fails', function (): void {
        ['handler' => $handler, 'logger' => $logger] = createLoggingFailedJobHandler();
        $job = new HandlerFailableJob();
        $job->setId('job-7');

        $handler->handle($job, 'emails', new RuntimeException('smtp down'));

        expect($logger->entriesForLevel(LogLevel::Error)[0]['message'] ?? '')
            ->toBe(sprintf(
                '[marko/queue] Job %s (id job-7) failed on queue emails: RuntimeException: smtp down',
                HandlerFailableJob::class,
            ));
    });

    it('logs the original exception before calling the failed hook', function (): void {
        ['handler' => $handler, 'logger' => $logger] = createLoggingFailedJobHandler();
        $job = new HandlerLoggerProbeJob($logger);
        $job->setId('job-8');

        $handler->handle($job, 'emails', new RuntimeException('smtp down'));

        expect($job->loggedBeforeFailed)->toHaveCount(1)
            ->and($job->loggedBeforeFailed[0]['message'])->toContain(
                'failed on queue emails: RuntimeException: smtp down',
            );
    });

    it('keeps the original exception in the log when the failed hook throws', function (): void {
        ['handler' => $handler, 'logger' => $logger] = createLoggingFailedJobHandler();
        $job = new HandlerFailableJob(failedThrows: true);
        $job->setId('job-9');

        $handler->handle($job, 'emails', new RuntimeException('smtp down'));

        $errors = $logger->entriesForLevel(LogLevel::Error);

        expect($errors)->toHaveCount(2)
            ->and($errors[0]['message'])->toContain('failed on queue emails: RuntimeException: smtp down')
            ->and($errors[1]['message'])->toContain('failed() of job')
            ->and($errors[1]['message'])->toContain('LogicException: cleanup broke');
    });

    it('logs the failure for a job that has no failed hook', function (): void {
        ['handler' => $handler, 'logger' => $logger] = createLoggingFailedJobHandler();
        $job = new class () extends Job
        {
            public function handle(): void {}
        };
        $job->setId('plain');

        $handler->handle($job, 'default', new RuntimeException('boom'));

        $errors = $logger->entriesForLevel(LogLevel::Error);

        expect($errors)->toHaveCount(1)
            ->and($errors[0]['message'])->toContain('(id plain) failed on queue default: RuntimeException: boom');
    });

    it('gives a container-aware job its container while failed() runs, then releases it', function (): void {
        $service = new HandlerCleanupService();
        $container = new Container();
        $container->instance(HandlerCleanupService::class, $service);
        ['handler' => $handler] = createLoggingFailedJobHandler(container: $container);
        $job = new HandlerContainerAwareFailableJob();
        $job->setId('aware');

        $handler->handle($job, 'default', new RuntimeException('boom'));

        expect($job->resolvedInFailed)->toBe($service);
    });

    it(
        'stores a job whose payload cannot be serialized with a placeholder and still calls failed()',
        function (): void {
            ['handler' => $handler, 'repository' => $repository] = createLoggingFailedJobHandler();
            $job = new class () extends Job implements FailableJobInterface
            {
                public Closure $callback;

                public bool $failedCalled = false;

                public function __construct()
                {
                    $this->callback = fn (): null => null;
                }

                public function handle(): void {}

                public function failed(
                    Throwable $exception,
                ): void {
                    $this->failedCalled = true;
                }
            };
            $job->setId('closure-job');

            $handler->handle($job, 'default', new RuntimeException('boom'));

            $stored = $repository->find('closure-job');
            $payload = unserialize(createFailedJobHandlerEnvelope()->verifyAndUnwrap($stored->payload));

            expect($payload)->toBeArray()
                ->and($payload['class'])->toBe($job::class)
                ->and($stored->exception)->toContain('Job payload could not be serialized')
                ->and($job->failedCalled)->toBeTrue();
        },
    );

    it(
        'throws FailedJobNotStoredException naming the job, with the storage error as previous, when storing fails',
        function (): void {
            $log = new ArrayObject();
            ['handler' => $handler, 'events' => $events, 'logger' => $logger] = createLoggingFailedJobHandler(
                $log,
                repository: new ThrowingFailedJobRepository(),
            );
            $job = new HandlerFailableJob($log);
            $job->setId('job-store-broken');
            $storageError = null;
            $thrown = null;

            try {
                $handler->handle($job, 'emails', new RuntimeException('smtp down'));
            } catch (FailedJobNotStoredException $e) {
                $thrown = $e;
                $storageError = $e->getPrevious();
            }

            expect($thrown)->toBeInstanceOf(QueueException::class)
                ->and($thrown->getMessage())->toContain(HandlerFailableJob::class)
                ->and($thrown->getMessage())->toContain('job-store-broken')
                ->and($thrown->getContext())->toContain('emails')
                ->and($thrown->getContext())->toContain('smtp down')
                ->and($thrown->getContext())->toContain('failed_jobs table is gone')
                ->and($thrown->getSuggestion())->not->toBe('')
                ->and($storageError)->toBeInstanceOf(RuntimeException::class)
                ->and($storageError?->getMessage())->toBe('failed_jobs table is gone')
                ->and($job->failedWith)->toBe([])
                ->and($events->events)->toBe([])
                ->and($logger->entries)->toBe([]);
        },
    );
});

/**
 * Failed-job repository whose store() always throws, like a database that lost its failed_jobs table.
 */
class ThrowingFailedJobRepository extends LoggingFailedJobRepository
{
    public function store(
        FailedJob $failedJob,
    ): void {
        throw new RuntimeException('failed_jobs table is gone');
    }
}
