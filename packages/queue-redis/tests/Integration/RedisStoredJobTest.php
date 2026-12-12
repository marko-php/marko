<?php

declare(strict_types=1);

use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Queue\Command\RetryCommand;
use Marko\Queue\FailedJob;
use Marko\Queue\Redis\RedisQueueScripts;
use Marko\Queue\Redis\Tests\Fixtures\IntegrationRedis;
use Marko\Queue\Redis\Tests\Fixtures\QueueHarness;
use Marko\Queue\Tests\Fixtures\StoredJob;
use Marko\Queue\Tests\Fixtures\StoredJobPayloads;
use Marko\Queue\WorkerInterface;

/*
 * Jobs stored before job delays became Time\Duration must still load, run, release and retry. The payloads are
 * the literal strings in StoredJobPayloads, seeded the way the old code left them in Redis, never built here.
 */

pest()->group('integration-services');

beforeEach(function (): void {
    if (IntegrationRedis::unavailable()) {
        $this->markTestSkipped(IntegrationRedis::skipReason());
    }

    StoredJob::$handled = [];
    $this->harness = new QueueHarness(['encryption.key' => StoredJobPayloads::ENCRYPTION_KEY]);
});

afterEach(function (): void {
    if (isset($this->harness)) {
        $this->harness->flush();
    }
});

/**
 * Put a stored payload on the default queue as ready, with the one attempt it records.
 */
function seedStoredRedisJob(
    QueueHarness $harness,
    string $payload,
): void {
    $harness->client()->eval(
        RedisQueueScripts::PUSH,
        4,
        $harness->prefix . 'jobs:' . StoredJobPayloads::ID,
        $harness->prefix . 'queues:default',
        $harness->prefix . 'queues:default:delayed',
        $harness->prefix . 'queues:default:notify',
        'default',
        $payload,
        1,
        StoredJobPayloads::ID,
        $harness->clock->now()->getTimestamp(),
        '0',
    );
}

describe('RedisQueue with jobs stored before the upgrade', function (): void {
    it('pops a job stored before the upgrade with its state intact', function (): void {
        seedStoredRedisJob($this->harness, StoredJobPayloads::SUCCEEDS);

        /** @var StoredJob $job */
        $job = $this->harness->queue()->pop();

        expect($job)->toBeInstanceOf(StoredJob::class)
            ->and($job->id)->toBe(StoredJobPayloads::ID)
            ->and($job->attempts)->toBe(1)
            ->and($job->maxAttempts)->toBe(5)
            ->and($job->backoff)->toBe([5, 30, 120])
            ->and($job->timeout)->toBe(45)
            ->and($job->releaseDelay)->toBe(30);
    });

    it('runs and deletes a job stored before the upgrade', function (): void {
        seedStoredRedisJob($this->harness, StoredJobPayloads::SUCCEEDS);

        $this->harness->container->get(WorkerInterface::class)->work(once: true);

        expect(StoredJob::$handled)->toBe([StoredJob::SUCCEEDS])
            ->and($this->harness->client()->keys($this->harness->prefix . '*'))->toBeEmpty();
    });

    it('releases a job stored before the upgrade after the delay it asks for', function (): void {
        seedStoredRedisJob($this->harness, StoredJobPayloads::RELEASES);
        $queue = $this->harness->queue();

        $this->harness->container->get(WorkerInterface::class)->work(once: true);

        expect(StoredJob::$handled)->toBe([StoredJob::RELEASES])
            ->and($queue->pop())->toBeNull();

        $this->harness->clock->travel('+19 seconds');

        expect($queue->pop())->toBeNull();

        $this->harness->clock->travel('+1 second');

        expect($queue->pop()?->id)->toBe(StoredJobPayloads::ID);
    });

    it('retries a job stored before the upgrade after its own backoff when it throws', function (): void {
        seedStoredRedisJob($this->harness, StoredJobPayloads::THROWS);
        $queue = $this->harness->queue();

        $this->harness->container->get(WorkerInterface::class)->work(once: true);

        expect(StoredJob::$handled)->toBe([StoredJob::THROWS])
            ->and($queue->pop())->toBeNull();

        $this->harness->clock->travel('+29 seconds');

        expect($queue->pop())->toBeNull();

        $this->harness->clock->travel('+1 second');
        $retried = $queue->pop();

        expect($retried?->id)->toBe(StoredJobPayloads::ID)
            ->and($retried->attempts)->toBe(2);
    });

    it('pushes a failed job stored before the upgrade back to the queue with queue:retry', function (): void {
        $this->harness->failedJobs()->store(new FailedJob(
            id: StoredJobPayloads::ID,
            queue: 'default',
            payload: StoredJobPayloads::THROWS,
            exception: 'Stored job failed',
            failedAt: $this->harness->clock->now(),
        ));
        $stream = fopen('php://memory', 'r+');

        $exitCode = $this->harness->container->get(RetryCommand::class)->execute(
            new Input(['marko', 'queue:retry', StoredJobPayloads::ID]),
            new Output($stream),
        );

        /** @var StoredJob $job */
        $job = $this->harness->queue()->pop();

        expect($exitCode)->toBe(0)
            ->and($this->harness->failedJobs()->count())->toBe(0)
            ->and($job)->toBeInstanceOf(StoredJob::class)
            ->and($job->behaviour)->toBe(StoredJob::THROWS)
            ->and($job->attempts)->toBe(0)
            ->and($job->backoff)->toBe([5, 30, 120])
            ->and($job->timeout)->toBe(45);
    });
});
