<?php

declare(strict_types=1);

use Marko\Queue\Rabbitmq\Tests\Fixtures\IntegrationRabbitmq;
use Marko\Queue\Rabbitmq\Tests\Fixtures\TestJob;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Time\Duration;

/*
 * Runs RabbitmqQueue against a real broker (see IntegrationRabbitmq for the environment variables). Every
 * test uses a queue and an exchange of its own and deletes them afterwards.
 */

pest()->group('integration-services');

beforeEach(function (): void {
    if (IntegrationRabbitmq::unavailable()) {
        $this->markTestSkipped(IntegrationRabbitmq::skipReason());
    }

    $this->connection = IntegrationRabbitmq::connection();
    $this->exchange = IntegrationRabbitmq::uniqueName('live-exchange');
    $this->queueName = IntegrationRabbitmq::uniqueName('live-queue');
    // Registered before anything is created, so a failing test still cleans up
    $this->queues = [
        $this->queueName,
        $this->queueName . '_delay',
        $this->queueName . '_delay_0',
        $this->queueName . '_delay_1000',
        $this->queueName . '_delay_6000',
    ];
    $this->exchanges = [$this->exchange];
    $this->rabbitmqQueue = IntegrationRabbitmq::queue($this->connection, $this->exchange);
});

afterEach(function (): void {
    IntegrationRabbitmq::cleanUp($this->queues ?? [], $this->exchanges ?? []);
});

/**
 * Pop jobs until every wanted message has arrived or the deadline passes.
 *
 * @return list<array{message: string, seconds: float}> the messages in arrival order, with the seconds from $start
 */
function liveArrivals(
    object $test,
    int $wanted,
    float $start,
    float $deadlineSeconds = 12.0,
): array {
    $arrivals = [];
    $deadline = $start + $deadlineSeconds;

    while (
        count($arrivals) < $wanted
        && microtime(true) < $deadline
    ) {
        /** @var ?TestJob $job */
        $job = IntegrationRabbitmq::awaitJob($test->rabbitmqQueue, $test->queueName, 0.2);

        if ($job === null) {
            continue;
        }

        $arrivals[] = ['message' => $job->message, 'seconds' => microtime(true) - $start];
        $test->rabbitmqQueue->delete($job->id);
    }

    return $arrivals;
}

it('runs a short delay before a longer one queued earlier', function (): void {
    $start = microtime(true);

    $this->rabbitmqQueue->later(Duration::fromSeconds(6), new TestJob('long'), $this->queueName);
    $this->rabbitmqQueue->later(Duration::fromSeconds(1), new TestJob('short'), $this->queueName);

    $arrivals = liveArrivals($this, 2, $start);

    expect(array_column($arrivals, 'message'))->toBe(['short', 'long'])
        ->and($arrivals[0]['seconds'])->toBeLessThan(4.0);
});

it('runs a job released with a short delay before one released earlier with a longer delay', function (): void {
    $start = microtime(true);

    foreach ([['long', 6], ['short', 1]] as [$message, $seconds]) {
        $this->rabbitmqQueue->push(new TestJob($message), $this->queueName);
        $popped = $this->rabbitmqQueue->pop($this->queueName);
        $this->rabbitmqQueue->release($popped, Duration::fromSeconds($seconds));
    }

    $arrivals = liveArrivals($this, 2, $start);

    expect(array_column($arrivals, 'message'))->toBe(['short', 'long'])
        ->and($arrivals[0]['seconds'])->toBeLessThan(4.0);
});

it('runs a job pushed later with a zero delay at once', function (): void {
    $start = microtime(true);

    $this->rabbitmqQueue->later(Duration::fromSeconds(0), new TestJob('now'), $this->queueName);

    $arrivals = liveArrivals($this, 1, $start, 5.0);

    expect(array_column($arrivals, 'message'))->toBe(['now'])
        ->and($arrivals[0]['seconds'])->toBeLessThan(3.0);
});

it('still runs a job an earlier release left in the old delay queue', function (): void {
    // pop() declares the exchange and the queue and binds them, which the broker needs before the message expires
    $this->rabbitmqQueue->pop($this->queueName);

    $oldDelayQueue = $this->queueName . '_delay';
    $channel = $this->connection->channel();
    $channel->queue_declare(
        $oldDelayQueue,
        durable: true,
        auto_delete: false,
        arguments: new AMQPTable([
            'x-dead-letter-exchange' => $this->exchange,
            'x-dead-letter-routing-key' => $this->queueName,
        ]),
    );

    $start = microtime(true);
    $channel->basic_publish(
        new AMQPMessage(
            IntegrationRabbitmq::envelope()->wrap(new TestJob('old')->serialize()),
            [
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                'expiration' => '1000',
                'application_headers' => new AMQPTable(['job_id' => 'old-release']),
            ],
        ),
        '',
        $oldDelayQueue,
    );

    $arrivals = liveArrivals($this, 1, $start, 8.0);

    expect(array_column($arrivals, 'message'))->toBe(['old']);
});

it('can still push after asking for the size of a queue that did not exist', function (): void {
    $size = $this->rabbitmqQueue->size($this->queueName);

    $this->rabbitmqQueue->push(new TestJob('after size'), $this->queueName);

    // The broker counts a published message a moment later, so wait for it
    $deadline = microtime(true) + 5.0;

    $sizeAfterPush = $this->rabbitmqQueue->size($this->queueName);

    while (
        $sizeAfterPush !== 1
        && microtime(true) < $deadline
    ) {
        usleep(50_000);
        $sizeAfterPush = $this->rabbitmqQueue->size($this->queueName);
    }

    expect($size)->toBe(0)
        ->and($sizeAfterPush)->toBe(1);
});
