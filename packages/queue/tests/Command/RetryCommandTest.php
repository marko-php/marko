<?php

declare(strict_types=1);

use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginDiscovery;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;
use Marko\Core\RequestStateResetter;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Queue\Command\RetryCommand;
use Marko\Queue\Exceptions\QueueException;
use Marko\Queue\Exceptions\SerializationException;
use Marko\Queue\FailableJobInterface;
use Marko\Queue\FailedJob;
use Marko\Queue\FailedJobHandler;
use Marko\Queue\Job;
use Marko\Queue\JobEnvelope;
use Marko\Queue\JobInterface;
use Marko\Queue\JobRunner;
use Marko\Queue\Plugin\JobMethodsPlugin;
use Marko\Queue\PushResult;
use Marko\Queue\QueueConfig;
use Marko\Queue\QueueInterface;
use Marko\Queue\RetryPolicy;
use Marko\Queue\Tests\Command\Helpers;
use Marko\Queue\Tests\Command\StubFailedJobRepository;
use Marko\Queue\Tests\Fixtures\InMemoryQueue;
use Marko\Queue\Worker;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeLogger;
use Time\Duration;

/**
 * A simple test job for retry testing.
 */
class TestRetryJob extends Job
{
    public function __construct(
        public string $data = 'test',
    ) {}

    public function handle(): void
    {
        // Do nothing
    }
}

class RetryAllNoHandleJob extends Job {}

class RetryAllNarrowFailedJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    public function failed(
        RuntimeException $exception,
    ): void {}
}

/**
 * @param list<string> $previousKeys
 */
function createRetryCommandEnvelope(
    string $key = 'test-key-for-retry-command',
    array $previousKeys = [],
): JobEnvelope {
    return new JobEnvelope(
        new EncryptionConfig(
            new FakeConfigRepository(['encryption.key' => $key, 'encryption.previous_keys' => $previousKeys]),
        ),
    );
}

/**
 * Helper to create a FailedJob with an HMAC-signed wrapped payload.
 */
function createFailedJob(
    string $id,
    string $queue = 'default',
    ?JobEnvelope $envelope = null,
): FailedJob {
    $envelope ??= createRetryCommandEnvelope();
    $job = new TestRetryJob('test-data');

    return new FailedJob(
        id: $id,
        queue: $queue,
        payload: $envelope->wrap($job->serialize()),
        exception: 'Test exception',
        failedAt: new DateTimeImmutable('2024-01-01 12:00:00'),
    );
}

it('registers as queue:retry command via #[Command] attribute', function (): void {
    $reflection = new ReflectionClass(RetryCommand::class);
    $attributes = $reflection->getAttributes(Command::class);

    expect($attributes)->toHaveCount(1)
        ->and($attributes[0]->newInstance()->name)->toBe('queue:retry');
});

it('declares all as a flag on queue:retry', function (): void {
    $attribute = new ReflectionClass(RetryCommand::class)->getAttributes(Command::class)[0]->newInstance();

    expect($attribute->flags)->toBe(['all']);
});

it('implements CommandInterface', function (): void {
    $reflection = new ReflectionClass(RetryCommand::class);

    expect($reflection->implementsInterface(CommandInterface::class))->toBeTrue();
});

it('retries specific job by ID', function (): void {
    $failedJob = createFailedJob('a1b2c3d4-e5f6-7890-abcd-ef1234567890');
    $repository = Helpers::createStubFailedJobRepository([$failedJob]);
    $queue = Helpers::createStubQueue();

    $command = new RetryCommand($repository, $queue, createRetryCommandEnvelope());

    ['output' => $output] = Helpers::createOutputStream();
    $input = new Input(['marko', 'queue:retry', 'a1b2c3d4-e5f6-7890-abcd-ef1234567890']);

    $exitCode = $command->execute($input, $output);

    expect($exitCode)->toBe(0)
        ->and($queue->pushedJobs)->toHaveCount(1)
        ->and($queue->pushedJobs[0]['queue'])->toBe('default')
        ->and($repository->deletedIds)->toBe(['a1b2c3d4-e5f6-7890-abcd-ef1234567890']);
});

it('retries a failed job stored under a previous key', function (): void {
    $oldKey = base64_encode(str_repeat('o', 32));
    $newKey = base64_encode(str_repeat('n', 32));
    $repository = Helpers::createStubFailedJobRepository([
        createFailedJob('stored-before', envelope: createRetryCommandEnvelope($oldKey)),
    ]);
    $queue = Helpers::createStubQueue();
    $command = new RetryCommand($repository, $queue, createRetryCommandEnvelope($newKey, [$oldKey]));

    ['output' => $output] = Helpers::createOutputStream();
    $exitCode = $command->execute(new Input(['marko', 'queue:retry', 'stored-before']), $output);

    expect($exitCode)->toBe(0)
        ->and($queue->pushedJobs)->toHaveCount(1)
        ->and($repository->deletedIds)->toBe(['stored-before']);
});

it('supports all flag', function (): void {
    $failedJobs = [
        createFailedJob('job-1'),
        createFailedJob('job-2', 'emails'),
    ];
    $repository = Helpers::createStubFailedJobRepository($failedJobs);
    $queue = Helpers::createStubQueue();

    $command = new RetryCommand($repository, $queue, createRetryCommandEnvelope());

    ['output' => $output] = Helpers::createOutputStream();
    $input = new Input(['marko', 'queue:retry', '--all']);

    $exitCode = $command->execute($input, $output);

    expect($exitCode)->toBe(0)
        ->and($queue->pushedJobs)->toHaveCount(2)
        ->and($queue->pushedJobs[0]['queue'])->toBe('default')
        ->and($queue->pushedJobs[1]['queue'])->toBe('emails')
        ->and($repository->deletedIds)->toHaveCount(2);
});

it('shows success message for single job', function (): void {
    $failedJob = createFailedJob('a1b2c3d4-e5f6-7890-abcd-ef1234567890');
    $repository = Helpers::createStubFailedJobRepository([$failedJob]);
    $queue = Helpers::createStubQueue();

    $command = new RetryCommand($repository, $queue, createRetryCommandEnvelope());

    ['stream' => $stream, 'output' => $output] = Helpers::createOutputStream();
    $input = new Input(['marko', 'queue:retry', 'a1b2c3d4-e5f6-7890-abcd-ef1234567890']);

    $command->execute($input, $output);

    $result = Helpers::getOutputContent($stream);

    expect($result)
        ->toContain('a1b2c3d4-e5f6-7890-abcd-ef1234567890')
        ->toContain('pushed back to queue');
});

it('shows success message for all jobs', function (): void {
    $failedJobs = [
        createFailedJob('job-1'),
        createFailedJob('job-2'),
    ];
    $repository = Helpers::createStubFailedJobRepository($failedJobs);
    $queue = Helpers::createStubQueue();

    $command = new RetryCommand($repository, $queue, createRetryCommandEnvelope());

    ['stream' => $stream, 'output' => $output] = Helpers::createOutputStream();
    $input = new Input(['marko', 'queue:retry', '--all']);

    $command->execute($input, $output);

    $result = Helpers::getOutputContent($stream);

    expect($result)->toContain('2 jobs pushed back to queue');
});

it('handles invalid ID', function (): void {
    $repository = Helpers::createStubFailedJobRepository();
    $queue = Helpers::createStubQueue();

    $command = new RetryCommand($repository, $queue, createRetryCommandEnvelope());

    ['stream' => $stream, 'output' => $output] = Helpers::createOutputStream();
    $input = new Input(['marko', 'queue:retry', 'non-existent-job-id']);

    $exitCode = $command->execute($input, $output);

    $result = Helpers::getOutputContent($stream);

    expect($exitCode)->toBe(1)
        ->and($result)->toContain('not found');
});

it('requires job ID or --all flag', function (): void {
    $repository = Helpers::createStubFailedJobRepository();
    $queue = Helpers::createStubQueue();

    $command = new RetryCommand($repository, $queue, createRetryCommandEnvelope());

    ['stream' => $stream, 'output' => $output] = Helpers::createOutputStream();
    $input = new Input(['marko', 'queue:retry']);

    $exitCode = $command->execute($input, $output);

    $result = Helpers::getOutputContent($stream);

    expect($exitCode)->toBe(1)
        ->and($result)->toContain('Please provide a job ID or use --all flag');
});

it('resets a retried job\'s attempts to zero before re-queuing', function (): void {
    $envelope = createRetryCommandEnvelope();

    // Create a job that has already been attempted 3 times (at maxAttempts)
    $job = new TestRetryJob('test-data');
    $job->incrementAttempts();
    $job->incrementAttempts();
    $job->incrementAttempts();

    $failedJob = new FailedJob(
        id: 'failed-job-001',
        queue: 'default',
        payload: $envelope->wrap($job->serialize()),
        exception: 'Test exception',
        failedAt: new DateTimeImmutable('2024-01-01 12:00:00'),
    );

    $repository = Helpers::createStubFailedJobRepository([$failedJob]);
    $queue = Helpers::createStubQueue();

    $command = new RetryCommand($repository, $queue, $envelope);

    ['output' => $output] = Helpers::createOutputStream();
    $input = new Input(['marko', 'queue:retry', 'failed-job-001']);

    $command->execute($input, $output);

    /** @var TestRetryJob $pushedJob */
    $pushedJob = $queue->pushedJobs[0]['job'];

    expect($pushedJob->attempts)->toBe(0);
});

it(
    'resets a retried job\'s exception count, retry deadline and release request before re-queuing',
    function (string $mode): void {
        $envelope = createRetryCommandEnvelope();
        $job = new TestRetryJob('test-data');
        $job->incrementAttempts();
        $job->incrementExceptions();
        $job->setRetryDeadline(new DateTimeImmutable('2024-01-01 11:00:00'));
        $job->release(Duration::fromSeconds(30));
        $failedJob = new FailedJob(
            id: 'failed-job-002',
            queue: 'default',
            payload: $envelope->wrap($job->serialize()),
            exception: 'Test exception',
            failedAt: new DateTimeImmutable('2024-01-01 12:00:00'),
        );
        $queue = Helpers::createStubQueue();
        $command = new RetryCommand(Helpers::createStubFailedJobRepository([$failedJob]), $queue, $envelope);
        ['output' => $output] = Helpers::createOutputStream();
        $argv = $mode === 'all' ? ['marko', 'queue:retry', '--all'] : ['marko', 'queue:retry', 'failed-job-002'];

        $command->execute(new Input($argv), $output);

        /** @var TestRetryJob $pushedJob */
        $pushedJob = $queue->pushedJobs[0]['job'];

        expect($pushedJob->attempts)->toBe(0)
            ->and($pushedJob->exceptions)->toBe(0)
            ->and($pushedJob->retryDeadline)->toBeNull()
            ->and($pushedJob->releaseDelay)->toBeNull();
    },
)->with(['single', 'all']);

class RetryFailableJob extends Job implements FailableJobInterface
{
    public int $failedCalls = 0;

    public function handle(): void {}

    public function failed(
        Throwable $exception,
    ): void {
        $this->failedCalls++;
    }
}

it('does not call failed() on a job it retries', function (string $mode): void {
    $envelope = createRetryCommandEnvelope();
    $failedJob = new FailedJob(
        id: 'failable-001',
        queue: 'default',
        payload: $envelope->wrap(new RetryFailableJob()->serialize()),
        exception: 'Test exception',
        failedAt: new DateTimeImmutable('2024-01-01 12:00:00'),
    );
    $queue = Helpers::createStubQueue();
    $command = new RetryCommand(Helpers::createStubFailedJobRepository([$failedJob]), $queue, $envelope);
    ['output' => $output] = Helpers::createOutputStream();
    $argv = $mode === 'all' ? ['marko', 'queue:retry', '--all'] : ['marko', 'queue:retry', 'failable-001'];

    $command->execute(new Input($argv), $output);

    /** @var RetryFailableJob $pushedJob */
    $pushedJob = $queue->pushedJobs[0]['job'];

    expect($pushedJob)->toBeInstanceOf(RetryFailableJob::class)
        ->and($pushedJob->failedCalls)->toBe(0);
})->with(['single', 'all']);

it('resets attempts when retrying all failed jobs', function (): void {
    $envelope = createRetryCommandEnvelope();

    $job1 = new TestRetryJob('data-1');
    $job1->incrementAttempts();
    $job1->incrementAttempts();
    $job1->incrementAttempts();

    $job2 = new TestRetryJob('data-2');
    $job2->incrementAttempts();

    $failedJobs = [
        new FailedJob(
            id: 'bulk-job-001',
            queue: 'default',
            payload: $envelope->wrap($job1->serialize()),
            exception: 'Exception 1',
            failedAt: new DateTimeImmutable('2024-01-01 12:00:00'),
        ),
        new FailedJob(
            id: 'bulk-job-002',
            queue: 'emails',
            payload: $envelope->wrap($job2->serialize()),
            exception: 'Exception 2',
            failedAt: new DateTimeImmutable('2024-01-01 12:00:00'),
        ),
    ];

    $repository = Helpers::createStubFailedJobRepository($failedJobs);
    $queue = Helpers::createStubQueue();

    $command = new RetryCommand($repository, $queue, $envelope);

    ['output' => $output] = Helpers::createOutputStream();
    $input = new Input(['marko', 'queue:retry', '--all']);

    $command->execute($input, $output);

    /** @var TestRetryJob $pushedJob1 */
    $pushedJob1 = $queue->pushedJobs[0]['job'];

    /** @var TestRetryJob $pushedJob2 */
    $pushedJob2 = $queue->pushedJobs[1]['job'];

    expect($pushedJob1->attempts)->toBe(0)
        ->and($pushedJob2->attempts)->toBe(0);
});

it('re-pushes the retried job to its original queue', function (): void {
    $envelope = createRetryCommandEnvelope();
    $failedJob = new FailedJob(
        id: 'queue-test-job',
        queue: 'notifications',
        payload: $envelope->wrap((new TestRetryJob('data'))->serialize()),
        exception: 'Test exception',
        failedAt: new DateTimeImmutable('2024-01-01 12:00:00'),
    );

    $repository = Helpers::createStubFailedJobRepository([$failedJob]);
    $queue = Helpers::createStubQueue();

    $command = new RetryCommand($repository, $queue, $envelope);

    ['output' => $output] = Helpers::createOutputStream();
    $input = new Input(['marko', 'queue:retry', 'queue-test-job']);

    $command->execute($input, $output);

    expect($queue->pushedJobs)->toHaveCount(1)
        ->and($queue->pushedJobs[0]['queue'])->toBe('notifications');
});

it('deletes the failed-job record after retrying', function (): void {
    $envelope = createRetryCommandEnvelope();
    $failedJob = new FailedJob(
        id: 'delete-test-job',
        queue: 'default',
        payload: $envelope->wrap((new TestRetryJob('data'))->serialize()),
        exception: 'Test exception',
        failedAt: new DateTimeImmutable('2024-01-01 12:00:00'),
    );

    $repository = Helpers::createStubFailedJobRepository([$failedJob]);
    $queue = Helpers::createStubQueue();

    $command = new RetryCommand($repository, $queue, $envelope);

    ['output' => $output] = Helpers::createOutputStream();
    $input = new Input(['marko', 'queue:retry', 'delete-test-job']);

    $command->execute($input, $output);

    expect($repository->deletedIds)->toBe(['delete-test-job']);
});

it('rejects a tampered failed-job payload in the retry command', function (): void {
    $envelope = createRetryCommandEnvelope();

    $fakeHmac = str_repeat('d', 64);
    $tamperedPayload = $fakeHmac . '.O:8:"EvilJob":0:{}';

    $failedJob = new FailedJob(
        id: 'tampered-job-id',
        queue: 'default',
        payload: $tamperedPayload,
        exception: 'Test exception',
        failedAt: new DateTimeImmutable('2024-01-01 12:00:00'),
    );

    $repository = Helpers::createStubFailedJobRepository([$failedJob]);
    $queue = Helpers::createStubQueue();

    $command = new RetryCommand($repository, $queue, $envelope);

    ['output' => $output] = Helpers::createOutputStream();
    $input = new Input(['marko', 'queue:retry', 'tampered-job-id']);

    expect(fn () => $command->execute($input, $output))
        ->toThrow(SerializationException::class);
});

/**
 * A failed-job row whose payload is the worker's placeholder for a job that could not be serialized.
 */
function createUnserializableFailedJob(
    string $id,
): FailedJob {
    return new FailedJob(
        id: $id,
        queue: 'default',
        payload: createRetryCommandEnvelope()->wrap(serialize([
            'class' => 'App\Jobs\ClosureJob',
            'serialization_error' => "Serialization of 'Closure' is not allowed",
        ])),
        exception: 'Closure job failed',
        failedAt: new DateTimeImmutable('2024-01-01 12:00:00'),
    );
}

it('refuses to retry a failed job whose payload could not be serialized', function (): void {
    $repository = Helpers::createStubFailedJobRepository([createUnserializableFailedJob('closure-job')]);
    $queue = Helpers::createStubQueue();
    $command = new RetryCommand($repository, $queue, createRetryCommandEnvelope());

    ['output' => $output, 'stream' => $stream] = Helpers::createOutputStream();
    $exitCode = $command->execute(new Input(['marko', 'queue:retry', 'closure-job']), $output);

    expect($exitCode)->toBe(1)
        ->and(Helpers::getOutputContent($stream))
        ->toContain('Job closure-job cannot be retried')
        ->toContain('App\Jobs\ClosureJob')
        ->toContain("Serialization of 'Closure' is not allowed")
        ->and($queue->pushedJobs)->toBeEmpty()
        ->and($repository->deletedIds)->toBeEmpty();
});

it('skips failed jobs whose payload could not be serialized when retrying all', function (): void {
    $repository = Helpers::createStubFailedJobRepository([
        createFailedJob('job-1'),
        createUnserializableFailedJob('closure-job'),
        createFailedJob('job-2'),
    ]);
    $queue = Helpers::createStubQueue();
    $command = new RetryCommand($repository, $queue, createRetryCommandEnvelope());

    ['output' => $output, 'stream' => $stream] = Helpers::createOutputStream();
    $exitCode = $command->execute(new Input(['marko', 'queue:retry', '--all']), $output);

    expect($exitCode)->toBe(1)
        ->and(Helpers::getOutputContent($stream))
        ->toContain('Job closure-job cannot be retried')
        ->toContain('2 jobs pushed back to queue.')
        ->toContain('1 job skipped.')
        ->and($queue->pushedJobs)->toHaveCount(2)
        ->and($repository->deletedIds)->toBe(['job-1', 'job-2']);
});

it('refuses to retry a failed job whose payload is not a job', function (): void {
    $failedJob = new FailedJob(
        id: 'not-a-job',
        queue: 'default',
        payload: createRetryCommandEnvelope()->wrap(serialize('just a string')),
        exception: 'Test exception',
        failedAt: new DateTimeImmutable('2024-01-01 12:00:00'),
    );
    $repository = Helpers::createStubFailedJobRepository([$failedJob]);
    $queue = Helpers::createStubQueue();
    $command = new RetryCommand($repository, $queue, createRetryCommandEnvelope());

    ['output' => $output, 'stream' => $stream] = Helpers::createOutputStream();
    $exitCode = $command->execute(new Input(['marko', 'queue:retry', 'not-a-job']), $output);

    expect($exitCode)->toBe(1)
        ->and(Helpers::getOutputContent($stream))->toContain('Job not-a-job cannot be retried')
        ->and($queue->pushedJobs)->toBeEmpty();
});

/**
 * Service a retried job gets from whichever container the worker has.
 */
class RetryRecordingService
{
    public int $calls = 0;

    public function run(): void
    {
        $this->calls++;
    }
}

/**
 * Job that takes RetryRecordingService as a parameter of handle().
 */
class RetryServiceJob extends Job
{
    public private(set) int $attemptsWhenHandled = 0;

    public function handle(
        RetryRecordingService $service,
    ): void {
        $this->attemptsWhenHandled = $this->attempts;
        $service->run();
    }
}

/**
 * In-memory queue: push() stores a job and pop() hands it back.
 */
class RetryRoundTripQueue implements QueueInterface
{
    /** @var list<JobInterface> */
    private array $jobs = [];

    public function push(
        JobInterface $job,
        ?string $queue = null,
    ): PushResult {
        $job->setId('round-trip-job');
        $this->jobs[] = $job;

        return PushResult::pushed('round-trip-job');
    }

    public function later(
        Duration $delay,
        JobInterface $job,
        ?string $queue = null,
    ): PushResult {
        return $this->push($job, $queue);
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
 * A container whose binding for RetryRecordingService throws, as a service that is down.
 */
function createFailingRetryContainer(): ContainerInterface
{
    $container = new Container();
    $container->bind(
        RetryRecordingService::class,
        fn (): never => throw new RuntimeException('Service unavailable: ' . RetryRecordingService::class),
    );

    return $container;
}

function createRetryWorker(
    QueueInterface $queue,
    StubFailedJobRepository $failedJobRepository,
    ContainerInterface $container,
): Worker {
    return new Worker(
        $queue,
        new FailedJobHandler(
            $failedJobRepository,
            createRetryCommandEnvelope(),
            new JobRunner($container, new FakeEventDispatcher()),
            new FakeEventDispatcher(),
            new FakeClock(),
            logger: new FakeLogger(),
        ),
        new QueueConfig(new FakeConfigRepository([
            'queue.queue' => 'default',
            'queue.max_attempts' => 1,
        ])),
        new JobRunner($container, new FakeEventDispatcher()),
        new RetryPolicy(new QueueConfig(new FakeConfigRepository([
            'queue.queue' => 'default',
            'queue.max_attempts' => 1,
        ])), new FakeClock()),
        clock: new FakeClock(),
        logger: new FakeLogger(),
        requestStateResetter: new RequestStateResetter(new Container()),
    );
}

/**
 * Fail a RetryServiceJob for the last time under a container whose service is down.
 *
 * @return array{queue: RetryRoundTripQueue, failed: StubFailedJobRepository}
 */
function failServiceJobForTheLastTime(): array
{
    $queue = new RetryRoundTripQueue();
    $failedRepository = Helpers::createStubFailedJobRepository();
    $queue->push(new RetryServiceJob());

    createRetryWorker($queue, $failedRepository, createFailingRetryContainer())->work(once: true);

    return ['queue' => $queue, 'failed' => $failedRepository];
}

it('stores a job as failed when its service cannot be resolved', function (): void {
    ['failed' => $failedRepository] = failServiceJobForTheLastTime();

    $stored = unserialize(createRetryCommandEnvelope()->verifyAndUnwrap($failedRepository->all()[0]->payload));

    expect($stored)->toBeInstanceOf(RetryServiceJob::class)
        ->and($failedRepository->all()[0]->exception)->toContain('Service unavailable');
});

it('retries a stored failed job and runs it with the services of a fresh container', function (): void {
    ['queue' => $queue, 'failed' => $failedRepository] = failServiceJobForTheLastTime();

    $service = new RetryRecordingService();
    $freshContainer = new Container();
    $freshContainer->instance(RetryRecordingService::class, $service);

    ['output' => $output] = Helpers::createOutputStream();
    $exitCode = new RetryCommand($failedRepository, $queue, createRetryCommandEnvelope())
        ->execute(new Input(['marko', 'queue:retry', 'round-trip-job']), $output);

    createRetryWorker($queue, $failedRepository, $freshContainer)->work(once: true);

    expect($exitCode)->toBe(0)
        ->and($service->calls)->toBe(1)
        ->and($failedRepository->count())->toBe(0);
});

it('resets the retried job attempts before it runs again', function (): void {
    ['queue' => $queue, 'failed' => $failedRepository] = failServiceJobForTheLastTime();

    ['output' => $output] = Helpers::createOutputStream();
    new RetryCommand($failedRepository, $queue, createRetryCommandEnvelope())
        ->execute(new Input(['marko', 'queue:retry', 'round-trip-job']), $output);

    /** @var RetryServiceJob $retried */
    $retried = $queue->pop();
    $queue->push($retried);

    $freshContainer = new Container();
    $freshContainer->instance(RetryRecordingService::class, new RetryRecordingService());
    createRetryWorker($queue, $failedRepository, $freshContainer)->work(once: true);

    expect($retried->attemptsWhenHandled)->toBe(1);
});

/**
 * A queue whose every push is skipped, as the unique-job plugin skips a duplicate.
 */
class SkippingRetryQueue extends RetryRoundTripQueue
{
    public function push(
        JobInterface $job,
        ?string $queue = null,
    ): PushResult {
        return PushResult::skipped('Unique job lock "unique-job:TestRetryJob:1" is held.');
    }
}

it('keeps the failed-job row and reports the reason when the retry push is skipped', function (): void {
    $repository = Helpers::createStubFailedJobRepository([createFailedJob('held-job')]);
    $command = new RetryCommand($repository, new SkippingRetryQueue(), createRetryCommandEnvelope());

    ['output' => $output, 'stream' => $stream] = Helpers::createOutputStream();
    $exitCode = $command->execute(new Input(['marko', 'queue:retry', 'held-job']), $output);

    expect($exitCode)->toBe(1)
        ->and(Helpers::getOutputContent($stream))
        ->toContain('Job held-job was not pushed back to queue')
        ->toContain('Unique job lock "unique-job:TestRetryJob:1" is held.')
        ->and($repository->deletedIds)->toBeEmpty();
});

it('keeps the failed-job rows of skipped pushes when retrying all', function (): void {
    $repository = Helpers::createStubFailedJobRepository([createFailedJob('job-1'), createFailedJob('job-2')]);
    $command = new RetryCommand($repository, new SkippingRetryQueue(), createRetryCommandEnvelope());

    ['output' => $output, 'stream' => $stream] = Helpers::createOutputStream();
    $exitCode = $command->execute(new Input(['marko', 'queue:retry', '--all']), $output);

    expect($exitCode)->toBe(1)
        ->and(Helpers::getOutputContent($stream))
        ->toContain('Job job-1 was not pushed back to queue')
        ->toContain('0 jobs pushed back to queue.')
        ->toContain('2 jobs skipped.')
        ->and($repository->deletedIds)->toBeEmpty();
});

it('skips an undecodable-payload failed job in queue:retry and retries the others', function (): void {
    $envelope = createRetryCommandEnvelope();
    $repository = Helpers::createStubFailedJobRepository([createFailedJob('good-job')]);
    Helpers::storeUndecodablePayload($repository, $envelope, 'poison-1', 'emails', 'tampered-bytes');
    $queue = Helpers::createStubQueue();
    $command = new RetryCommand($repository, $queue, $envelope);

    ['stream' => $allStream, 'output' => $allOutput] = Helpers::createOutputStream();
    $allExitCode = $command->execute(new Input(['marko', 'queue:retry', '--all']), $allOutput);
    $allResult = Helpers::getOutputContent($allStream);

    ['stream' => $singleStream, 'output' => $singleOutput] = Helpers::createOutputStream();
    $singleExitCode = $command->execute(new Input(['marko', 'queue:retry', 'poison-1']), $singleOutput);
    $singleResult = Helpers::getOutputContent($singleStream);

    expect($allExitCode)->toBe(1)
        ->and($queue->pushedJobs)->toHaveCount(1)
        ->and($repository->deletedIds)->toBe(['good-job'])
        ->and($repository->find('poison-1'))->not->toBeNull()
        ->and($allResult)
        ->toContain('Job poison-1 cannot be retried')
        ->toContain('could not be verified or decoded when it was popped')
        ->toContain('1 job skipped.')
        ->and($singleExitCode)->toBe(1)
        ->and($singleResult)
        ->toContain('Job poison-1 cannot be retried')
        ->toContain('could not be verified or decoded when it was popped');
})->issue(419);

/**
 * A queue resolved from a container with the real JobMethodsPlugin, as an app resolves it. The driver is
 * InMemoryQueue, which has no checks of its own, so only the plugin can refuse a job.
 */
function createRetryAllPluginQueue(): QueueInterface
{
    $container = new Container();
    $registry = new PluginRegistry();
    $registry->register(new PluginDiscovery()->parsePluginClass(JobMethodsPlugin::class));
    $container->setPluginInterceptor(new PluginInterceptor($container, $registry, new InterceptorClassGenerator()));
    $container->bind(QueueInterface::class, InMemoryQueue::class);

    return $container->get(QueueInterface::class);
}

function createRetryAllFailedJob(
    string $id,
    JobInterface $job,
): FailedJob {
    return new FailedJob(
        id: $id,
        queue: 'default',
        payload: createRetryCommandEnvelope()->wrap($job->serialize()),
        exception: 'Test exception',
        failedAt: new DateTimeImmutable('2024-01-01 12:00:00'),
    );
}

it('reports a job without a valid handle() when retrying all and retries the others', function (
    JobInterface $badJob,
    string $badClass,
    string $reason,
): void {
    $queue = createRetryAllPluginQueue();
    $repository = Helpers::createStubFailedJobRepository([
        createFailedJob('job-1'),
        createRetryAllFailedJob('bad-job', $badJob),
        createFailedJob('job-2'),
    ]);
    $command = new RetryCommand($repository, $queue, createRetryCommandEnvelope());

    ['output' => $output, 'stream' => $stream] = Helpers::createOutputStream();
    $exitCode = $command->execute(new Input(['marko', 'queue:retry', '--all']), $output);

    expect($exitCode)->toBe(1)
        ->and(Helpers::getOutputContent($stream))
        ->toContain('Job bad-job cannot be retried:')
        ->toContain($badClass)
        ->toContain($reason)
        ->toContain('2 jobs pushed back to queue.')
        ->toContain('1 job skipped.')
        ->and($queue->size())->toBe(2)
        ->and($repository->deletedIds)->toBe(['job-1', 'job-2'])
        ->and($repository->find('bad-job'))->not->toBeNull();
})->with([
    'no handle()' => [
        new RetryAllNoHandleJob(),
        RetryAllNoHandleJob::class,
        'The class has no handle() method.',
    ],
    'failed() without a Throwable' => [
        new RetryAllNarrowFailedJob(),
        RetryAllNarrowFailedJob::class,
        'which not every Throwable fits.',
    ],
]);

it('reports a row it cannot verify when retrying all and retries the others', function (): void {
    $otherKeyRow = createFailedJob('old-key-job', envelope: createRetryCommandEnvelope('a-previous-key'));
    $repository = Helpers::createStubFailedJobRepository([
        createFailedJob('job-1'),
        $otherKeyRow,
        createFailedJob('job-2'),
    ]);
    $queue = Helpers::createStubQueue();
    $command = new RetryCommand($repository, $queue, createRetryCommandEnvelope());

    ['output' => $output, 'stream' => $stream] = Helpers::createOutputStream();
    $exitCode = $command->execute(new Input(['marko', 'queue:retry', '--all']), $output);

    expect($exitCode)->toBe(1)
        ->and(Helpers::getOutputContent($stream))
        ->toContain('Job old-key-job cannot be retried:')
        ->toContain('encryption.key or a key in encryption.previous_keys')
        ->toContain('list the key it was stored under in ENCRYPTION_PREVIOUS_KEYS')
        ->toContain('unless that key leaked')
        ->toContain('was not unserialized')
        ->toContain('2 jobs pushed back to queue.')
        ->toContain('1 job skipped.')
        ->not->toContain($otherKeyRow->payload)
        ->and($queue->pushedJobs)->toHaveCount(2)
        ->and($repository->deletedIds)->toBe(['job-1', 'job-2'])
        ->and($repository->find('old-key-job'))->not->toBeNull();
});

it('throws when the signing key is empty when retrying all', function (): void {
    $repository = Helpers::createStubFailedJobRepository([createFailedJob('job-1')]);
    $queue = Helpers::createStubQueue();
    $command = new RetryCommand($repository, $queue, createRetryCommandEnvelope(''));

    ['output' => $output] = Helpers::createOutputStream();

    expect(fn () => $command->execute(new Input(['marko', 'queue:retry', '--all']), $output))
        ->toThrow(SerializationException::class)
        ->and($queue->pushedJobs)->toBeEmpty()
        ->and($repository->deletedIds)->toBeEmpty();
});

/**
 * A queue whose backend is down: every push throws, as a broker driver does.
 */
class RetryAllBrokenQueue extends RetryRoundTripQueue
{
    public function push(
        JobInterface $job,
        ?string $queue = null,
    ): PushResult {
        throw new QueueException(
            message: 'The broker is down.',
            context: 'While pushing a job',
            suggestion: 'Start the broker',
        );
    }
}

it('stops retrying all when the queue itself fails', function (): void {
    $repository = Helpers::createStubFailedJobRepository([createFailedJob('job-1'), createFailedJob('job-2')]);
    $command = new RetryCommand($repository, new RetryAllBrokenQueue(), createRetryCommandEnvelope());

    ['output' => $output, 'stream' => $stream] = Helpers::createOutputStream();

    expect(fn () => $command->execute(new Input(['marko', 'queue:retry', '--all']), $output))
        ->toThrow(QueueException::class, 'The broker is down.')
        ->and($repository->deletedIds)->toBeEmpty()
        ->and(Helpers::getOutputContent($stream))->not->toContain('cannot be retried');
});

it('still throws for a job without a valid handle() when retrying it by id', function (): void {
    $repository = Helpers::createStubFailedJobRepository([
        createRetryAllFailedJob('bad-job', new RetryAllNoHandleJob()),
    ]);
    $command = new RetryCommand($repository, createRetryAllPluginQueue(), createRetryCommandEnvelope());

    ['output' => $output] = Helpers::createOutputStream();

    expect(fn () => $command->execute(new Input(['marko', 'queue:retry', 'bad-job']), $output))
        ->toThrow(QueueException::class)
        ->and($repository->deletedIds)->toBeEmpty()
        ->and($repository->find('bad-job'))->not->toBeNull();
});
