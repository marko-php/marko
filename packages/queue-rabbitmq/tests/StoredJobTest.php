<?php

declare(strict_types=1);

use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Container\Container;
use Marko\Core\RequestStateResetter;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Queue\Command\RetryCommand;
use Marko\Queue\FailedJob;
use Marko\Queue\FailedJobHandler;
use Marko\Queue\JobEnvelope;
use Marko\Queue\JobRunner;
use Marko\Queue\QueueConfig;
use Marko\Queue\Rabbitmq\Exchange\ExchangeConfig;
use Marko\Queue\Rabbitmq\Exchange\ExchangeType;
use Marko\Queue\Rabbitmq\RabbitmqFailedJobRepository;
use Marko\Queue\Rabbitmq\RabbitmqQueue;
use Marko\Queue\Rabbitmq\Tests\Fixtures\StoredJobBroker;
use Marko\Queue\RetryPolicy;
use Marko\Queue\Tests\Fixtures\FakeProcessControl;
use Marko\Queue\Tests\Fixtures\StoredJob;
use Marko\Queue\Tests\Fixtures\StoredJobPayloads;
use Marko\Queue\Worker;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeLogger;
use PhpAmqpLib\Wire\AMQPTable;

beforeEach(function (): void {
    StoredJob::$handled = [];
});

function storedRabbitmqJobEnvelope(): JobEnvelope
{
    return new JobEnvelope(new EncryptionConfig(new FakeConfigRepository([
        'encryption.key' => StoredJobPayloads::ENCRYPTION_KEY,
        'encryption.previous_keys' => [],
    ])));
}

/**
 * A queue whose default queue holds the payload, as an earlier release left it.
 */
function storedRabbitmqJobQueue(
    StoredJobBroker $broker,
    string $payload,
): RabbitmqQueue {
    $broker->seed('default', $payload, [
        'delivery_mode' => 2,
        'application_headers' => new AMQPTable(['job_id' => StoredJobPayloads::ID]),
    ]);

    return new RabbitmqQueue(
        $broker->connection(),
        new ExchangeConfig(name: 'test-exchange', type: ExchangeType::Direct),
        storedRabbitmqJobEnvelope(),
    );
}

test('it pops a job stored before the upgrade with its state intact', function (): void {
    $queue = storedRabbitmqJobQueue(new StoredJobBroker(), StoredJobPayloads::SUCCEEDS);

    $job = $queue->pop();

    expect($job)->toBeInstanceOf(StoredJob::class)
        ->and($job->id)->toBe(StoredJobPayloads::ID)
        ->and($job->attempts)->toBe(1)
        ->and($job->maxAttempts)->toBe(5)
        ->and($job->backoff)->toBe([5, 30, 120])
        ->and($job->timeout)->toBe(45)
        ->and($job->releaseDelay)->toBe(30);
});

/**
 * The real worker over the queue, with the real retry policy and job runner.
 */
function storedRabbitmqJobWorker(
    StoredJobBroker $broker,
    RabbitmqQueue $queue,
): Worker {
    $envelope = storedRabbitmqJobEnvelope();
    $clock = new FakeClock();
    $logger = new FakeLogger();
    $events = new FakeEventDispatcher();
    $runner = new JobRunner(new Container(), $events);
    $config = new QueueConfig(new FakeConfigRepository([
        'queue.queue' => 'default',
        'queue.max_attempts' => 3,
        'queue.retry_after' => 90,
    ]));

    return new Worker(
        $queue,
        new FailedJobHandler(
            new RabbitmqFailedJobRepository($broker->connection()),
            $envelope,
            $runner,
            $events,
            $clock,
            $logger,
        ),
        $config,
        $runner,
        new RetryPolicy($config, $clock),
        $clock,
        $logger,
        new RequestStateResetter(new Container()),
        new FakeProcessControl(),
    );
}

test('it runs and deletes a job stored before the upgrade', function (): void {
    $broker = new StoredJobBroker();
    $queue = storedRabbitmqJobQueue($broker, StoredJobPayloads::SUCCEEDS);

    storedRabbitmqJobWorker($broker, $queue)->work(once: true);

    expect(StoredJob::$handled)->toBe([StoredJob::SUCCEEDS])
        ->and($broker->ackedTags)->toBe([1])
        ->and($broker->published)->toBeEmpty()
        ->and($queue->pop())->toBeNull();
});

test('it releases a job stored before the upgrade after the delay it asks for', function (): void {
    $broker = new StoredJobBroker();
    $queue = storedRabbitmqJobQueue($broker, StoredJobPayloads::RELEASES);

    storedRabbitmqJobWorker($broker, $queue)->work(once: true);

    expect(StoredJob::$handled)->toBe([StoredJob::RELEASES])
        ->and($broker->published)->toBe([['queue' => 'default_delay_20000', 'expiration' => null]])
        ->and($broker->ackedTags)->toBe([1])
        ->and($queue->pop())->toBeNull();

    $broker->expire('default_delay_20000');
    /** @var StoredJob $job */
    $job = $queue->pop();

    expect($job)->toBeInstanceOf(StoredJob::class)
        ->and($job->id)->toBe(StoredJobPayloads::ID)
        ->and($job->behaviour)->toBe(StoredJob::RELEASES);
});

test('it retries a job stored before the upgrade after its own backoff when it throws', function (): void {
    $broker = new StoredJobBroker();
    $queue = storedRabbitmqJobQueue($broker, StoredJobPayloads::THROWS);

    storedRabbitmqJobWorker($broker, $queue)->work(once: true);

    expect(StoredJob::$handled)->toBe([StoredJob::THROWS])
        ->and($broker->published)->toBe([['queue' => 'default_delay_30000', 'expiration' => null]])
        ->and($broker->ackedTags)->toBe([1])
        ->and($queue->pop())->toBeNull();

    $broker->expire('default_delay_30000');
    $job = $queue->pop();

    expect($job)->toBeInstanceOf(StoredJob::class)
        ->and($job->attempts)->toBe(2)
        ->and($job->backoff)->toBe([5, 30, 120]);
});

test('it pushes a failed job stored before the upgrade back to the queue with queue:retry', function (): void {
    $broker = new StoredJobBroker();
    $repository = new RabbitmqFailedJobRepository($broker->connection());
    $repository->store(new FailedJob(
        id: StoredJobPayloads::ID,
        queue: 'default',
        payload: StoredJobPayloads::THROWS,
        exception: 'Stored job failed',
        failedAt: new DateTimeImmutable('2026-12-01T10:00:00Z'),
    ));
    $queue = new RabbitmqQueue(
        $broker->connection(),
        new ExchangeConfig(name: 'test-exchange', type: ExchangeType::Direct),
        storedRabbitmqJobEnvelope(),
    );
    $stream = fopen('php://memory', 'w+');

    $exitCode = new RetryCommand($repository, $queue, storedRabbitmqJobEnvelope())->execute(
        new Input(['marko', 'queue:retry', StoredJobPayloads::ID]),
        new Output($stream),
    );

    /** @var StoredJob $job */
    $job = $queue->pop();

    expect($exitCode)->toBe(0)
        ->and($repository->count())->toBe(0)
        ->and($job)->toBeInstanceOf(StoredJob::class)
        ->and($job->behaviour)->toBe(StoredJob::THROWS)
        ->and($job->attempts)->toBe(0)
        ->and($job->maxAttempts)->toBe(5)
        ->and($job->backoff)->toBe([5, 30, 120])
        ->and($job->timeout)->toBe(45);
});
