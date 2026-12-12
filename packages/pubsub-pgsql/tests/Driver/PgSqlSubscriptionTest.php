<?php

declare(strict_types=1);

use Amp\Pipeline\Queue;
use Amp\Postgres\PostgresListener;
use Amp\Postgres\PostgresNotification;
use Marko\PubSub\Message;
use Marko\PubSub\PgSql\Driver\PgSqlSubscription;
use Marko\PubSub\Subscription;
use Revolt\EventLoop;
use Time\Duration;

class SubscriptionMockPostgresListener implements PostgresListener, IteratorAggregate
{
    public bool $unlistenCalled = false;

    /** @param PostgresNotification[] $notifications */
    public function __construct(
        private readonly string $channel,
        private readonly array $notifications = [],
    ) {}

    public function getChannel(): string
    {
        return $this->channel;
    }

    public function isListening(): bool
    {
        return !$this->unlistenCalled;
    }

    public function unlisten(): void
    {
        $this->unlistenCalled = true;
    }

    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->notifications);
    }
}

/**
 * A listener that yields notifications indefinitely (simulates a live PG channel).
 * Yields $initial notifications then infinite 'filler' notifications.
 */
class InfiniteSubscriptionMockPostgresListener implements PostgresListener, IteratorAggregate
{
    public bool $unlistenCalled = false;

    /** @param PostgresNotification[] $initial */
    public function __construct(
        private readonly string $channel,
        private readonly array $initial = [],
    ) {}

    public function getChannel(): string
    {
        return $this->channel;
    }

    public function isListening(): bool
    {
        return !$this->unlistenCalled;
    }

    public function unlisten(): void
    {
        $this->unlistenCalled = true;
    }

    public function getIterator(): Generator
    {
        foreach ($this->initial as $notification) {
            yield $notification;
        }

        while (!$this->unlistenCalled) {
            yield new PostgresNotification(channel: $this->channel, pid: 0, payload: 'filler');
        }
    }
}

it('creates PgSqlSubscription implementing Subscription interface', function (): void {
    $subscription = new PgSqlSubscription([], '');

    expect($subscription)->toBeInstanceOf(Subscription::class);
});

it('iterates notifications as Message value objects with channel and payload', function (): void {
    $notifications = [
        new PostgresNotification(channel: 'marko_events', pid: 1, payload: '{"type":"user.created"}'),
        new PostgresNotification(channel: 'marko_events', pid: 2, payload: '{"type":"user.updated"}'),
    ];
    $listener = new SubscriptionMockPostgresListener('marko_events', $notifications);
    $subscription = new PgSqlSubscription([$listener], 'marko_');

    $messages = iterator_to_array($subscription->getIterator());

    expect($messages)->toHaveCount(2)
        ->and($messages[0])->toBeInstanceOf(Message::class)
        ->and($messages[0]->channel)->toBe('events')
        ->and($messages[0]->payload)->toBe('{"type":"user.created"}')
        ->and($messages[1]->channel)->toBe('events')
        ->and($messages[1]->payload)->toBe('{"type":"user.updated"}');
});

it('strips prefix from channel name in received messages', function (): void {
    $notifications = [
        new PostgresNotification(channel: 'app_prefix_orders', pid: 1, payload: 'order-placed'),
    ];
    $listener = new SubscriptionMockPostgresListener('app_prefix_orders', $notifications);
    $subscription = new PgSqlSubscription([$listener], 'app_prefix_');

    $messages = iterator_to_array($subscription->getIterator());

    expect($messages)->toHaveCount(1)
        ->and($messages[0]->channel)->toBe('orders')
        ->and($messages[0]->payload)->toBe('order-placed');
});

it('cancels subscription by calling unlisten on all PostgresListeners', function (): void {
    $listener1 = new SubscriptionMockPostgresListener('marko_events');
    $listener2 = new SubscriptionMockPostgresListener('marko_notifications');
    $subscription = new PgSqlSubscription([$listener1, $listener2], 'marko_');

    $subscription->cancel();

    expect($listener1->unlistenCalled)->toBeTrue()
        ->and($listener2->unlistenCalled)->toBeTrue();
});

it('multiplexes pgsql listeners so a non-first channel notification is delivered', function (): void {
    $listener0 = new SubscriptionMockPostgresListener('app_first');
    $listener1 = new SubscriptionMockPostgresListener('app_second', [
        new PostgresNotification(channel: 'app_second', pid: 1, payload: 'hello-from-second'),
    ]);
    $subscription = new PgSqlSubscription([$listener0, $listener1], 'app_');

    $messages = iterator_to_array($subscription->getIterator());

    expect($messages)->toHaveCount(1)
        ->and($messages[0]->channel)->toBe('second')
        ->and($messages[0]->payload)->toBe('hello-from-second');
});

it('does not block pgsql delivery on the first listener', function (): void {
    $listener0 = new InfiniteSubscriptionMockPostgresListener(
        channel: 'app_first',
        initial: [new PostgresNotification(channel: 'app_first', pid: 1, payload: 'from-first')],
    );
    $listener1 = new SubscriptionMockPostgresListener('app_second', [
        new PostgresNotification(channel: 'app_second', pid: 2, payload: 'from-second'),
    ]);
    $subscription = new PgSqlSubscription([$listener0, $listener1], 'app_');

    // Collect only 2 messages — if sequential, listener0 runs forever and listener1 is never reached
    $messages = [];
    foreach ($subscription->getIterator() as $message) {
        $messages[] = $message;
        if (count($messages) >= 2) {
            $subscription->cancel();
            break;
        }
    }

    $channels = array_map(fn (Message $m) => $m->channel, $messages);
    expect($channels)->toContain('second');
});

/**
 * A listener fed from a queue, as a live listener is: it waits for notifications
 * and its unlisten() completes the stream, as amphp does.
 */
class QueueBackedSubscriptionPostgresListener implements PostgresListener, IteratorAggregate
{
    private readonly Queue $queue;

    private bool $listening = true;

    public function __construct(
        private readonly string $channel,
    ) {
        $this->queue = new Queue();
    }

    public function getChannel(): string
    {
        return $this->channel;
    }

    public function isListening(): bool
    {
        return $this->listening;
    }

    public function unlisten(): void
    {
        if (!$this->listening) {
            return;
        }

        $this->listening = false;
        $this->queue->complete();
    }

    public function getIterator(): Generator
    {
        foreach ($this->queue->iterate() as $notification) {
            yield $notification;
        }
    }

    public function notifyAt(
        float $seconds,
        string $payload,
    ): string {
        return EventLoop::delay($seconds, function () use ($payload): void {
            $this->queue->pushAsync(
                new PostgresNotification(channel: $this->channel, pid: 0, payload: $payload),
            )->ignore();
        });
    }
}

/**
 * @param string[] $timers
 */
function cancelSubscriptionTestTimers(
    array $timers,
): void {
    foreach ($timers as $timer) {
        EventLoop::cancel($timer);
    }
}

it('delivers a busy channel while another channel is quiet', function (): void {
    $quiet = new QueueBackedSubscriptionPostgresListener('app_quiet');
    $busy = new QueueBackedSubscriptionPostgresListener('app_busy');
    $subscription = new PgSqlSubscription([$quiet, $busy], 'app_');
    $timers = [
        EventLoop::repeat(1, static function (): void {}),
        $quiet->notifyAt(0.3, 'quiet-1'),
        $quiet->notifyAt(0.35, 'quiet-2'),
        $busy->notifyAt(0.02, 'busy-1'),
        $busy->notifyAt(0.04, 'busy-2'),
    ];
    $payloads = [];

    try {
        foreach ($subscription as $message) {
            $payloads[] = $message->payload;

            if (count($payloads) === 3) {
                break;
            }
        }
    } finally {
        cancelSubscriptionTestTimers($timers);
        $subscription->cancel();
    }

    expect($payloads)->toBe(['busy-1', 'busy-2', 'quiet-1']);
});

it('yields null after the idle interval and then the next message', function (): void {
    $listener = new QueueBackedSubscriptionPostgresListener('app_events');
    $subscription = new PgSqlSubscription([$listener], 'app_');
    $timers = [
        EventLoop::repeat(1, static function (): void {}),
        $listener->notifyAt(0.3, 'late'),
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
        cancelSubscriptionTestTimers($timers);
        $subscription->cancel();
    }

    $last = array_pop($seen);

    expect($seen)->not->toBeEmpty()
        ->and(array_filter($seen, static fn (?Message $message): bool => $message !== null))->toBeEmpty()
        ->and($last)->toBeInstanceOf(Message::class)
        ->and($last->channel)->toBe('events')
        ->and($last->payload)->toBe('late');
});

it('never yields null without an idle interval', function (): void {
    $listener = new QueueBackedSubscriptionPostgresListener('app_events');
    $subscription = new PgSqlSubscription([$listener], 'app_');
    $timers = [
        EventLoop::repeat(1, static function (): void {}),
        $listener->notifyAt(0.3, 'late'),
    ];
    $seen = [];

    try {
        foreach ($subscription as $message) {
            $seen[] = $message;

            break;
        }
    } finally {
        cancelSubscriptionTestTimers($timers);
        $subscription->cancel();
    }

    expect($seen)->toHaveCount(1)
        ->and($seen[0])->toBeInstanceOf(Message::class)
        ->and($seen[0]->payload)->toBe('late');
});

it('ends the iteration when the subscription is cancelled while waiting', function (): void {
    $listener = new QueueBackedSubscriptionPostgresListener('app_events');
    $subscription = new PgSqlSubscription([$listener], 'app_');
    $keepAlive = EventLoop::repeat(1, static function (): void {});
    $seen = [];
    $ended = true;

    try {
        foreach ($subscription->getIterator(Duration::fromMilliseconds(30)) as $message) {
            $seen[] = $message;

            if (count($seen) === 1) {
                $subscription->cancel();
            }

            if (count($seen) > 20) {
                $ended = false;

                break;
            }
        }
    } finally {
        EventLoop::cancel($keepAlive);
    }

    expect($ended)->toBeTrue()
        ->and($seen[0])->toBeNull()
        ->and($listener->isListening())->toBeFalse();
});
