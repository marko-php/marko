<?php

declare(strict_types=1);

use function Amp\async;

use Amp\CancelledException;
use Amp\Pipeline\DisposedException;
use Amp\Pipeline\Queue;
use Amp\Redis\Connection\RedisConnectionException;
use Amp\Redis\RedisSubscription as AmphpRedisSubscription;
use Amp\TimeoutCancellation;
use Marko\PubSub\Exceptions\PubSubException;
use Marko\PubSub\Message;
use Marko\PubSub\Redis\Driver\RedisSubscription;
use Marko\PubSub\Redis\RedisPubSubConnection;
use Marko\PubSub\Subscription;
use Revolt\EventLoop;
use Time\Duration;

function makeRedisSubscriptionEmptyAmphpSub(): AmphpRedisSubscription
{
    $queue = new Queue();
    $queue->complete();

    return new AmphpRedisSubscription($queue->iterate(), static function (): void {});
}

/**
 * @param array<int, mixed> $messages
 */
function makeRedisSubscriptionWithMessages(
    array $messages,
): AmphpRedisSubscription {
    $queue = new Queue(count($messages));
    foreach ($messages as $message) {
        $queue->push($message);
    }
    $queue->complete();

    return new AmphpRedisSubscription($queue->iterate(), static function (): void {});
}

it('creates RedisSubscription implementing Subscription interface', function (): void {
    $amphpSub = makeRedisSubscriptionEmptyAmphpSub();
    $subscription = new RedisSubscription([$amphpSub], 'marko:', ['orders']);

    expect($subscription)
        ->toBeInstanceOf(Subscription::class)
        ->toBeInstanceOf(RedisSubscription::class);
});

it('iterates messages as Message value objects with channel and payload', function (): void {
    $amphpSub = makeRedisSubscriptionWithMessages(['{"id":1}', '{"id":2}']);
    $subscription = new RedisSubscription([$amphpSub], 'marko:', ['orders']);

    $messages = iterator_to_array($subscription->getIterator());

    expect($messages)->toHaveCount(2)
        ->and($messages[0])->toBeInstanceOf(Message::class)
        ->and($messages[0]->channel)->toBe('orders')
        ->and($messages[0]->payload)->toBe('{"id":1}')
        ->and($messages[0]->pattern)->toBeNull()
        ->and($messages[1]->channel)->toBe('orders')
        ->and($messages[1]->payload)->toBe('{"id":2}');
});

it('strips prefix from channel name in received messages', function (): void {
    // Pattern subscriptions: amphp yields [payload, matchedChannel] tuples
    $amphpSub = makeRedisSubscriptionWithMessages([
        ['hello', 'myapp:orders'],
        ['world', 'myapp:events'],
    ]);
    $subscription = new RedisSubscription([$amphpSub], 'myapp:', patterns: ['events:*']);

    $messages = iterator_to_array($subscription->getIterator());

    expect($messages)->toHaveCount(2)
        ->and($messages[0]->channel)->toBe('orders')
        ->and($messages[0]->payload)->toBe('hello')
        ->and($messages[0]->pattern)->toBe('events:*')
        ->and($messages[1]->channel)->toBe('events')
        ->and($messages[1]->payload)->toBe('world');
});

it('delivers a redis message published to a non-first subscribed channel', function (): void {
    $firstSub = makeRedisSubscriptionEmptyAmphpSub();
    $secondSub = makeRedisSubscriptionWithMessages(['payload-from-second']);
    $subscription = new RedisSubscription([$firstSub, $secondSub], 'app:', ['first', 'second']);

    $messages = iterator_to_array($subscription->getIterator());

    expect($messages)->toHaveCount(1)
        ->and($messages[0]->channel)->toBe('second')
        ->and($messages[0]->payload)->toBe('payload-from-second');
});

it('delivers a message on a later channel while an earlier channel is still open', function (): void {
    // The first channel never completes, as a live Redis subscription never does
    $openQueue = new Queue();
    $firstSub = new AmphpRedisSubscription($openQueue->iterate(), static function (): void {});
    $secondSub = makeRedisSubscriptionWithMessages(['payload-from-second']);
    $subscription = new RedisSubscription([$firstSub, $secondSub], 'app:', ['first', 'second']);
    $iterator = $subscription->getIterator();

    $message = async(static fn (): Message => $iterator->current())
        ->await(new TimeoutCancellation(1.0));

    expect($message->channel)->toBe('second')
        ->and($message->payload)->toBe('payload-from-second');

    $subscription->cancel();
});

it('keeps per-channel order when reading several channels at once', function (): void {
    $firstSub = makeRedisSubscriptionWithMessages(['a1', 'a2']);
    $secondSub = makeRedisSubscriptionWithMessages(['b1', 'b2']);
    $subscription = new RedisSubscription([$firstSub, $secondSub], 'app:', ['a', 'b']);

    $payloads = [];

    foreach ($subscription as $message) {
        $payloads[$message->channel][] = $message->payload;
    }

    expect($payloads)->toBe(['a' => ['a1', 'a2'], 'b' => ['b1', 'b2']]);
});

it('cancels subscription via cancel method', function (): void {
    $queue = new Queue();
    $amphpSub = new AmphpRedisSubscription($queue->iterate(), static function (): void {});
    $subscription = new RedisSubscription([$amphpSub], 'marko:', ['orders']);

    $subscription->cancel();

    // After cancel(), the iterator is disposed; pushing to queue will throw DisposedException
    expect(fn () => $queue->push('test'))->toThrow(DisposedException::class);
});

/**
 * A subscription over open queues, as live Redis subscriptions are: each queue
 * stays open until it is cancelled.
 *
 * @return array{0: RedisSubscription, 1: Queue[]}
 */
function makeRedisSubscriptionOverOpenQueues(
    int $channelCount,
): array {
    $queues = [];
    $amphpSubscriptions = [];
    $channels = [];

    for ($index = 0; $index < $channelCount; $index++) {
        $queues[$index] = new Queue();
        $amphpSubscriptions[$index] = new AmphpRedisSubscription(
            $queues[$index]->iterate(),
            static function (): void {},
        );
        $channels[$index] = 'channel-' . $index;
    }

    return [new RedisSubscription($amphpSubscriptions, 'app:', $channels), $queues];
}

function pushRedisSubscriptionTestValueAt(
    Queue $queue,
    float $seconds,
    string $payload,
): string {
    return EventLoop::delay($seconds, static function () use ($queue, $payload): void {
        $queue->pushAsync($payload)->ignore();
    });
}

/**
 * @param string[] $timers
 */
function cancelRedisSubscriptionTestTimers(
    array $timers,
): void {
    foreach ($timers as $timer) {
        EventLoop::cancel($timer);
    }
}

it('yields null after the idle interval and then the next message', function (int $channelCount): void {
    [$subscription, $queues] = makeRedisSubscriptionOverOpenQueues($channelCount);
    $timers = [
        EventLoop::repeat(1, static function (): void {}),
        pushRedisSubscriptionTestValueAt($queues[$channelCount - 1], 0.3, 'late'),
    ];
    $seen = [];

    try {
        foreach ($subscription->getIterator(Duration::fromMilliseconds(50)) as $message) {
            $seen[] = $message;

            if ($message !== null) {
                break;
            }
        }
    } finally {
        cancelRedisSubscriptionTestTimers($timers);
        $subscription->cancel();
    }

    $last = array_pop($seen);

    expect($seen)->not->toBeEmpty()
        ->and(array_filter($seen, static fn (?Message $message): bool => $message !== null))->toBeEmpty()
        ->and($last)->toBeInstanceOf(Message::class)
        ->and($last->channel)->toBe('channel-' . ($channelCount - 1))
        ->and($last->payload)->toBe('late');
})->with([
    'one channel' => [1],
    'two channels' => [2],
]);

it('never yields null without an idle interval', function (): void {
    [$subscription, $queues] = makeRedisSubscriptionOverOpenQueues(1);
    $timers = [
        EventLoop::repeat(1, static function (): void {}),
        pushRedisSubscriptionTestValueAt($queues[0], 0.3, 'late'),
    ];
    $seen = [];

    try {
        foreach ($subscription as $message) {
            $seen[] = $message;

            break;
        }
    } finally {
        cancelRedisSubscriptionTestTimers($timers);
        $subscription->cancel();
    }

    expect($seen)->toHaveCount(1)
        ->and($seen[0])->toBeInstanceOf(Message::class)
        ->and($seen[0]->payload)->toBe('late');
});

it(
    'ends the iteration when the subscription is cancelled while waiting',
    function (int $channelCount, ?Duration $idleAfter): void {
        [$subscription] = makeRedisSubscriptionOverOpenQueues($channelCount);
        $timers = [
            EventLoop::repeat(1, static function (): void {}),
            EventLoop::delay(0.15, static function () use ($subscription): void {
                $subscription->cancel();
            }),
        ];
        $messages = [];
        $ended = true;

        try {
            foreach ($subscription->getIterator($idleAfter) as $message) {
                if ($message !== null) {
                    $messages[] = $message;
                }

                if (count($messages) > 0) {
                    $ended = false;

                    break;
                }
            }
        } finally {
            cancelRedisSubscriptionTestTimers($timers);
        }

        expect($ended)->toBeTrue()
            ->and($messages)->toBeEmpty();
    },
)->with([
    'one channel' => [1, null],
    'two channels' => [2, null],
    'one channel with idle interval' => [1, Duration::fromMilliseconds(40)],
    'two channels with idle interval' => [2, Duration::fromMilliseconds(40)],
]);

it('loses no message across many idle ticks', function (): void {
    [$subscription, $queues] = makeRedisSubscriptionOverOpenQueues(1);
    $moments = [0.02, 0.021, 0.08, 0.15, 0.152, 0.153, 0.25, 0.31, 0.311, 0.4, 0.47, 0.48];
    $timers = [
        EventLoop::repeat(1, static function (): void {}),
        EventLoop::delay(5, static function () use ($subscription): void {
            $subscription->cancel();
        }),
    ];
    $expected = [];

    foreach ($moments as $position => $moment) {
        $expected[] = 'message-' . $position;
        $timers[] = pushRedisSubscriptionTestValueAt($queues[0], $moment, 'message-' . $position);
    }

    $payloads = [];
    $ticks = 0;

    try {
        foreach ($subscription->getIterator(Duration::fromMilliseconds(10)) as $message) {
            if ($message === null) {
                $ticks++;

                continue;
            }

            $payloads[] = $message->payload;

            if (count($payloads) === count($expected)) {
                break;
            }
        }
    } finally {
        cancelRedisSubscriptionTestTimers($timers);
        $subscription->cancel();
    }

    expect($ticks)->toBeGreaterThan(0)
        ->and($payloads)->toBe($expected);
});

/**
 * Read a subscription that fails to connect, as the idle loop of a worker does, and return what it threw.
 * The loop gives up after 10 seconds so that null ticks for ever show up as a failure.
 */
function readRedisSubscriptionTestFailure(
    RedisSubscription $subscription,
): ?Throwable {
    return async(static function () use ($subscription): ?Throwable {
        $deadline = hrtime(true) + 10_000_000_000;

        try {
            foreach ($subscription->getIterator(Duration::fromMilliseconds(5)) as $unused) {
                if (hrtime(true) > $deadline) {
                    return new RuntimeException('The loop kept running and never reported the error');
                }
            }
        } catch (Throwable $throwable) {
            return $throwable;
        }

        return null;
    })->await(new TimeoutCancellation(10.0, 'The read did not finish'));
}

it('reports a connect timeout as a failed connection, not as an idle tick', function (): void {
    $queue = new Queue();
    $queue->error(new RedisConnectionException('timed out', 0, new CancelledException()));
    $amphpSub = new AmphpRedisSubscription($queue->iterate(), static function (): void {});
    $subscription = new RedisSubscription(
        [$amphpSub],
        'app:',
        ['orders'],
        connection: new RedisPubSubConnection(host: 'redis.example.com', port: 6390),
    );

    $thrown = readRedisSubscriptionTestFailure($subscription);

    expect($thrown)->toBeInstanceOf(PubSubException::class)
        ->and($thrown->getContext())->toContain('failed: redis.example.com:6390: timed out')
        ->and($thrown->getPrevious())->toBeInstanceOf(RedisConnectionException::class);
});

it('reports a failed connection of a subscription built without its connection', function (): void {
    $queue = new Queue();
    $queue->error(new RedisConnectionException('refused by the server'));
    $amphpSub = new AmphpRedisSubscription($queue->iterate(), static function (): void {});
    $subscription = new RedisSubscription([$amphpSub], 'app:', ['orders']);

    $thrown = readRedisSubscriptionTestFailure($subscription);

    expect($thrown)->toBeInstanceOf(PubSubException::class)
        ->and($thrown->getContext())->toContain('refused by the server');
});
