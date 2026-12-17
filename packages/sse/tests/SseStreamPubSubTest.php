<?php

declare(strict_types=1);

use Amp\Pipeline\Queue;
use Amp\Redis\RedisSubscription as AmphpRedisSubscription;
use Marko\PubSub\Message;
use Marko\PubSub\Redis\Driver\RedisSubscription;
use Marko\Sse\Exceptions\SseException;
use Marko\Sse\SseEvent;
use Marko\Sse\SseStream;
use Marko\Testing\Fake\FakeClock;
use Revolt\EventLoop;
use Time\Duration;

/**
 * A real RedisSubscription over an in-memory queue on the channel "orders".
 */
function ssePubSubSubscription(
    Queue $queue,
): RedisSubscription {
    return new RedisSubscription(
        [new AmphpRedisSubscription($queue->iterate(), static function (): void {})],
        'marko:',
        ['orders'],
    );
}

/**
 * Drains the stream while the event loop stays alive. A message is pushed and the queue is
 * completed after $lateAfter seconds, so a stream that never ends on its own still returns.
 *
 * @return array{chunks: string[], elapsed: float}
 */
function ssePubSubDrain(
    Queue $queue,
    SseStream $stream,
    float $lateAfter = 30.0,
    ?Closure $beforeLate = null,
    ?string $lateMessage = 'late',
): array {
    $loopKeeper = EventLoop::repeat(1, static function (): void {});
    $late = EventLoop::delay($lateAfter, static function () use ($queue, $beforeLate, $lateMessage): void {
        if ($beforeLate !== null) {
            $beforeLate();
        }

        if ($lateMessage !== null) {
            $queue->pushAsync($lateMessage)->ignore();
        }

        $queue->complete();
    });
    $startedAt = microtime(true);

    try {
        $chunks = iterator_to_array($stream, preserve_keys: false);
    } finally {
        EventLoop::cancel($loopKeeper);
        EventLoop::cancel($late);
    }

    return [
        'chunks' => $chunks,
        'elapsed' => microtime(true) - $startedAt,
    ];
}

describe('SseStream over a pub/sub subscription', function (): void {
    it('sends a keepalive while a pub/sub subscription is idle', function (): void {
        $queue = new Queue();
        $stream = new SseStream(
            subscription: ssePubSubSubscription($queue),
            heartbeatInterval: Duration::fromSeconds(1),
            timeout: Duration::fromSeconds(3),
        );

        $result = ssePubSubDrain($queue, $stream);

        expect(array_unique($result['chunks']))->toBe([": keepalive\n\n"]);
    });

    it('ends an idle pub/sub stream at the timeout', function (): void {
        $queue = new Queue();
        $stream = new SseStream(
            subscription: ssePubSubSubscription($queue),
            heartbeatInterval: Duration::fromSeconds(1),
            timeout: Duration::fromSeconds(2),
        );

        $result = ssePubSubDrain($queue, $stream);

        // The late message only arrives if the stream did not end by itself at the timeout
        expect($result['elapsed'])->toBeGreaterThan(0.9)
            ->and($result['chunks'])->not->toContain((new SseEvent(data: 'late', event: 'orders'))->format());
    });

    it('delivers a message that arrives after several idle ticks', function (): void {
        $queue = new Queue();
        $stream = new SseStream(
            subscription: ssePubSubSubscription($queue),
            heartbeatInterval: Duration::fromSeconds(0),
            timeout: Duration::fromSeconds(30),
        );

        $result = ssePubSubDrain($queue, $stream, lateAfter: 1.0);
        $delivered = array_pop($result['chunks']);

        expect($delivered)->toBe((new SseEvent(data: 'late', event: 'orders'))->format())
            ->and(count($result['chunks']))->toBeGreaterThanOrEqual(2)
            ->and(array_unique($result['chunks']))->toBe([": keepalive\n\n"]);
    });

    it('delivers a message that was read when the timeout has just passed', function (): void {
        $queue = new Queue();
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $stream = new SseStream(
            subscription: ssePubSubSubscription($queue),
            heartbeatInterval: Duration::fromSeconds(9999),
            timeout: Duration::fromSeconds(5),
            clock: $clock,
        );

        $result = ssePubSubDrain(
            $queue,
            $stream,
            lateAfter: 0.3,
            beforeLate: static function () use ($clock): void {
                $clock->travel('+10 seconds');
            },
        );

        expect($result['chunks'])->toBe([(new SseEvent(data: 'late', event: 'orders'))->format()]);
    });

    it('sets the event id from the event factory', function (): void {
        $queue = new Queue();
        $stream = new SseStream(
            subscription: ssePubSubSubscription($queue),
            heartbeatInterval: Duration::fromSeconds(9999),
            timeout: Duration::fromSeconds(30),
            eventFactory: static fn (Message $message): SseEvent => new SseEvent(
                data: strtoupper($message->payload),
                event: $message->channel,
                id: 'id-' . $message->payload,
            ),
        );

        $result = ssePubSubDrain($queue, $stream, lateAfter: 0.3);

        expect($result['chunks'])->toBe([
            (new SseEvent(data: 'LATE', event: 'orders', id: 'id-late'))->format(),
        ]);
    });

    it('sends replayed events before live ones', function (): void {
        $queue = new Queue();
        $queue->pushAsync('live')->ignore();
        $stream = new SseStream(
            subscription: ssePubSubSubscription($queue),
            heartbeatInterval: Duration::fromSeconds(9999),
            timeout: Duration::fromSeconds(30),
            replay: static fn (): array => [
                new SseEvent(data: 'old-1', id: '1'),
                new SseEvent(data: 'old-2', id: '2'),
            ],
        );

        $result = ssePubSubDrain($queue, $stream, lateAfter: 0.5, lateMessage: null);

        expect($result['chunks'])->toBe([
            (new SseEvent(data: 'old-1', id: '1'))->format(),
            (new SseEvent(data: 'old-2', id: '2'))->format(),
            (new SseEvent(data: 'live', event: 'orders'))->format(),
        ]);
    });

    it('calls replay once and only after the subscription has started', function (): void {
        $queue = new Queue();
        $loopRan = false;
        $seenByReplay = [];
        EventLoop::queue(static function () use (&$loopRan): void {
            $loopRan = true;
        });
        $stream = new SseStream(
            subscription: ssePubSubSubscription($queue),
            heartbeatInterval: Duration::fromSeconds(0),
            timeout: Duration::fromSeconds(30),
            replay: static function () use (&$loopRan, &$seenByReplay): array {
                $seenByReplay[] = $loopRan;

                return [];
            },
        );

        ssePubSubDrain($queue, $stream, lateAfter: 0.8, lateMessage: null);

        expect($seenByReplay)->toBe([true]);
    });

    it('throws when an event factory is combined with a data provider', function (): void {
        $build = static fn (): SseStream => new SseStream(
            dataProvider: static fn (): array => [],
            eventFactory: static fn (Message $message): SseEvent => new SseEvent(data: $message->payload),
        );

        expect($build)->toThrow(SseException::class, 'eventFactory');
    });

    it('throws when a replay is combined with a data provider', function (): void {
        $build = static fn (): SseStream => new SseStream(
            dataProvider: static fn (): array => [],
            replay: static fn (): array => [],
        );

        expect($build)->toThrow(SseException::class, 'replay');
    });
});
