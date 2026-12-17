<?php

declare(strict_types=1);

use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Container\Container;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Queue\Command\RetryCommand;
use Marko\Queue\FailedJob;
use Marko\Queue\FailedJobHandler;
use Marko\Queue\JobEnvelope;
use Marko\Queue\JobRunner;
use Marko\Queue\QueueConfig;
use Marko\Queue\Sync\NullFailedJobRepository;
use Marko\Queue\Sync\SyncQueue;
use Marko\Queue\Sync\Tests\Fixtures\StoredJobFailedJobRepository;
use Marko\Queue\Tests\Fixtures\StoredJob;
use Marko\Queue\Tests\Fixtures\StoredJobPayloads;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeLogger;

/*
 * Jobs stored before job delays became Time\Duration. The payloads are the literal strings StoredJobPayloads
 * captured from that release; they are never built with serialize() here.
 */

beforeEach(function (): void {
    StoredJob::$handled = [];
});

function storedSyncJobEnvelope(): JobEnvelope
{
    return new JobEnvelope(new EncryptionConfig(new FakeConfigRepository([
        'encryption.key' => StoredJobPayloads::ENCRYPTION_KEY,
        'encryption.previous_keys' => [],
    ])));
}

function storedSyncJobQueue(): SyncQueue
{
    $envelope = storedSyncJobEnvelope();
    $events = new FakeEventDispatcher();
    $runner = new JobRunner(new Container(), $events);

    return new SyncQueue(
        $runner,
        new FailedJobHandler(
            new NullFailedJobRepository(),
            $envelope,
            $runner,
            $events,
            new FakeClock(),
            logger: new FakeLogger(),
        ),
        new QueueConfig(new FakeConfigRepository(['queue.queue' => 'default'])),
    );
}

test('it runs a failed job stored before the upgrade through queue:retry', function (): void {
    $repository = new StoredJobFailedJobRepository();
    $repository->store(new FailedJob(
        id: StoredJobPayloads::ID,
        queue: 'default',
        payload: StoredJobPayloads::SUCCEEDS,
        exception: 'Stored job failed',
        failedAt: new DateTimeImmutable('2026-12-01T10:00:00Z'),
    ));
    $stream = fopen('php://memory', 'w+');

    $exitCode = new RetryCommand($repository, storedSyncJobQueue(), storedSyncJobEnvelope())->execute(
        new Input(['marko', 'queue:retry', StoredJobPayloads::ID]),
        new Output($stream),
    );

    expect($exitCode)->toBe(0)
        ->and(StoredJob::$handled)->toBe([StoredJob::SUCCEEDS])
        ->and($repository->count())->toBe(0);
});

test('it runs a stored job that releases itself once', function (): void {
    $queue = storedSyncJobQueue();
    $job = StoredJob::unserialize(storedSyncJobEnvelope()->verifyAndUnwrap(StoredJobPayloads::RELEASES));

    $result = $queue->push($job);

    expect($result->pushed)->toBeTrue()
        ->and(StoredJob::$handled)->toBe([StoredJob::RELEASES])
        ->and($job->releaseDelay)->toBe(20)
        ->and($queue->release($job))->toBeFalse()
        ->and($queue->size())->toBe(0);
});
