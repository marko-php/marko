<?php

declare(strict_types=1);

use function Amp\async;
use function Amp\delay;

use Amp\TimeoutCancellation;
use Marko\PubSub\Message;
use Marko\PubSub\PgSql\Driver\PgSqlPublisher;
use Marko\PubSub\PgSql\Driver\PgSqlSubscriber;
use Marko\PubSub\PgSql\PgSqlPubSubConnection;
use Marko\PubSub\PublisherInterface;
use Marko\PubSub\PubSubConfig;
use Marko\PubSub\Redis\Driver\RedisPublisher;
use Marko\PubSub\Redis\Driver\RedisSubscriber;
use Marko\PubSub\Redis\RedisPubSubConnection;
use Marko\PubSub\SubscriberInterface;
use Marko\PubSub\Subscription;
use Marko\Sse\SseStream;
use Marko\Testing\Fake\FakeConfigRepository;
use Time\Duration;

/*
 * These tests run SseStream over a real Redis and a real Postgres (the
 * integration-services group). They are skipped, with the reason, unless the
 * server's host variable is set and reachable; with MARKO_INTEGRATION_REQUIRED
 * set (CI) an unusable server is a failure.
 *
 *   docker compose -f tests/Integration/compose.yml up -d --wait
 *   REDIS_HOST=127.0.0.1 MARKO_TEST_PGSQL_HOST=127.0.0.1 MARKO_TEST_PGSQL_USERNAME=marko \
 *   MARKO_TEST_PGSQL_PASSWORD=marko ./vendor/bin/pest -c phpunit.xml --group=integration-services packages/sse/tests/Integration
 */

pest()->group('integration-services');

/**
 * Null when the driver's server is usable, otherwise why the test is skipped.
 *
 * @throws RuntimeException When MARKO_INTEGRATION_REQUIRED is set and the server is unusable
 */
function pubSubStreamLiveSkipReason(
    string $driver,
): ?string {
    $reason = null;

    if ($driver === 'redis') {
        $host = (string) getenv('REDIS_HOST');
        $port = (int) (getenv('REDIS_PORT') ?: 6379);
        $label = 'Redis';
        $unset = 'REDIS_HOST is not set. Start Redis with `docker compose -f tests/Integration/compose.yml up -d` and run with REDIS_HOST=127.0.0.1.';
    } else {
        $host = (string) getenv('MARKO_TEST_PGSQL_HOST');
        $port = (int) (getenv('MARKO_TEST_PGSQL_PORT') ?: 5432);
        $label = 'Postgres';
        $unset = 'MARKO_TEST_PGSQL_HOST is not set. Start Postgres with `docker compose -f tests/Integration/compose.yml up -d` and run with MARKO_TEST_PGSQL_HOST=127.0.0.1 MARKO_TEST_PGSQL_USERNAME=marko MARKO_TEST_PGSQL_PASSWORD=marko.';
    }

    if ($host === '') {
        $reason = $unset;
    } elseif (
        $driver === 'pgsql'
        && !extension_loaded('pgsql')
        && !extension_loaded('pq')
    ) {
        $reason = 'amphp/postgres needs ext-pgsql or ext-pq, and neither is loaded.';
    } else {
        set_error_handler(static fn (): bool => true);

        try {
            $socket = fsockopen($host, $port, $errorCode, $errorMessage, 1.0);
        } finally {
            restore_error_handler();
        }

        if ($socket === false) {
            $reason = "$label is not reachable at $host:$port ($errorMessage).";
        } else {
            fclose($socket);
        }
    }

    $required = in_array(strtolower((string) getenv('MARKO_INTEGRATION_REQUIRED')), ['1', 'true', 'yes'], true);

    if (
        $reason !== null
        && $required
    ) {
        throw new RuntimeException("MARKO_INTEGRATION_REQUIRED is set but $label is unusable: $reason");
    }

    return $reason;
}

/**
 * The driver's own subscriber and publisher on one connection. The prefix is
 * random per test and short enough to stay inside a Postgres identifier.
 *
 * @return array{subscriber: SubscriberInterface, publisher: PublisherInterface, subscribed: Closure(list<string>, bool=): void}
 */
function pubSubStreamLiveFixture(
    string $driver,
): array {
    $config = new PubSubConfig(new FakeConfigRepository([
        'pubsub.driver' => $driver,
        'pubsub.prefix' => 'sse_' . bin2hex(random_bytes(4)) . '_',
    ]));

    if ($driver === 'redis') {
        $connection = new RedisPubSubConnection(
            host: (string) getenv('REDIS_HOST'),
            port: (int) (getenv('REDIS_PORT') ?: 6379),
        );

        return [
            'subscriber' => new RedisSubscriber($connection, $config),
            'publisher' => new RedisPublisher($connection, $config),
            // The SUBSCRIBE is sent when the event loop first runs, so an idle tick does not prove it
            'subscribed' => static function (array $channels, bool $present = true) use ($connection, $config): void {
                $prefixed = array_map(static fn (string $channel): string => $config->prefix() . $channel, $channels);

                pubSubStreamLiveWaitUntil(
                    static function () use ($connection, $prefixed, $present): bool {
                        $reply = $connection->client()->execute('PUBSUB', 'NUMSUB', ...$prefixed);

                        for ($i = 1; $i < count($reply); $i += 2) {
                            if (((int) $reply[$i] > 0) !== $present) {
                                return false;
                            }
                        }

                        return true;
                    },
                    $present ? 'every channel is subscribed' : 'no channel is subscribed',
                );
            },
        ];
    }

    $connection = new PgSqlPubSubConnection(
        host: (string) getenv('MARKO_TEST_PGSQL_HOST'),
        port: (int) (getenv('MARKO_TEST_PGSQL_PORT') ?: 5432),
        user: getenv('MARKO_TEST_PGSQL_USERNAME') ?: 'postgres',
        password: getenv('MARKO_TEST_PGSQL_PASSWORD') ?: null,
        database: getenv('MARKO_TEST_PGSQL_DATABASE') ?: 'marko_test',
    );

    return [
        'subscriber' => new PgSqlSubscriber($connection, $config),
        'publisher' => new PgSqlPublisher($connection, $config),
        // LISTEN is done when subscribe() returns, and listening twice on a channel fails loudly
        'subscribed' => static function (array $channels, bool $present = true): void {},
    ];
}

/**
 * Lets the event loop run until the condition holds, failing after the timeout.
 */
function pubSubStreamLiveWaitUntil(
    Closure $condition,
    string $description,
    float $timeout = 15.0,
): void {
    $deadline = microtime(true) + $timeout;

    while (!$condition()) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException("Timed out after {$timeout}s waiting until $description.");
        }

        delay(0.01);
    }
}

/**
 * Every chunk the stream sends until it ends. A stream that never ends fails
 * at the deadline instead of hanging the run.
 *
 * @return list<string>
 */
function pubSubStreamLiveCollect(
    SseStream $stream,
    float $deadline = 20.0,
): array {
    return async(static function () use ($stream): array {
        $chunks = [];

        foreach ($stream as $chunk) {
            $chunks[] = $chunk;
        }

        return $chunks;
    })->await(new TimeoutCancellation($deadline, 'The stream did not end in time'));
}

/**
 * The first message a subscription delivers, skipping idle ticks.
 */
function pubSubStreamLiveFirstMessage(
    Subscription $subscription,
    float $deadline = 15.0,
): Message {
    return async(static function () use ($subscription): Message {
        foreach ($subscription->getIterator(Duration::fromMilliseconds(250)) as $message) {
            if ($message !== null) {
                return $message;
            }
        }

        throw new RuntimeException('The subscription ended without a message.');
    })->await(new TimeoutCancellation($deadline, 'Timed out waiting for a pub/sub message'));
}

it('sends keepalives and ends at the timeout on an idle live subscription', function (string $driver): void {
    $reason = pubSubStreamLiveSkipReason($driver);

    if ($reason !== null) {
        $this->markTestSkipped($reason);
    }

    ['subscriber' => $subscriber] = pubSubStreamLiveFixture($driver);
    $subscription = $subscriber->subscribe('idle');
    $stream = new SseStream(
        subscription: $subscription,
        heartbeatInterval: Duration::fromSeconds(1),
        timeout: Duration::fromSeconds(2),
    );
    $startedAt = microtime(true);

    try {
        $chunks = pubSubStreamLiveCollect($stream);
        $elapsed = microtime(true) - $startedAt;

        // Whole-second clock readings: the 2 s timeout is hit after 1 to 2 s of real time, plus a tick
        expect(array_unique($chunks))->toBe([": keepalive\n\n"])
            ->and($elapsed)
            ->toBeGreaterThanOrEqual(1.0)
            ->toBeLessThan(10.0);
    } finally {
        $stream->close();
    }
})->with(['redis', 'pgsql']);

it('delivers messages from every channel after repeated idle ticks', function (string $driver): void {
    $reason = pubSubStreamLiveSkipReason($driver);

    if ($reason !== null) {
        $this->markTestSkipped($reason);
    }

    ['subscriber' => $subscriber, 'publisher' => $publisher, 'subscribed' => $subscribed] = pubSubStreamLiveFixture(
        $driver,
    );
    $subscription = $subscriber->subscribe('alpha', 'beta');
    $expected = [['alpha', 'one'], ['beta', 'two'], ['alpha', 'three'], ['beta', 'four']];
    $seen = new stdClass();
    $seen->ticks = 0;
    $seen->received = [];

    $consumer = async(static function () use ($subscription, $expected, $seen): void {
        foreach ($subscription->getIterator(Duration::fromMilliseconds(250)) as $message) {
            if ($message === null) {
                $seen->ticks++;

                continue;
            }

            // Idle ticks since the previous message
            $seen->received[] = [$seen->ticks, $message->channel, $message->payload];
            $seen->ticks = 0;

            if (count($seen->received) === count($expected)) {
                return;
            }
        }
    });

    try {
        $subscribed(['alpha', 'beta']);

        foreach ($expected as $index => [$channel, $payload]) {
            pubSubStreamLiveWaitUntil(static fn (): bool => $seen->ticks >= 5, 'five idle ticks have passed');
            $publisher->publish($channel, new Message(channel: $channel, payload: $payload));
            pubSubStreamLiveWaitUntil(
                static fn (): bool => count($seen->received) === $index + 1,
                "message '$payload' arrives",
            );
        }

        $consumer->await(new TimeoutCancellation(15.0, 'The consumer did not finish'));

        expect(array_column($seen->received, 1))->toBe(['alpha', 'beta', 'alpha', 'beta'])
            ->and(array_column($seen->received, 2))->toBe(['one', 'two', 'three', 'four'])
            ->and(min(array_column($seen->received, 0)))->toBeGreaterThanOrEqual(5);
    } finally {
        $subscription->cancel();
    }
})->with(['redis', 'pgsql']);

it('keeps the connection usable after the stream has ended', function (string $driver): void {
    $reason = pubSubStreamLiveSkipReason($driver);

    if ($reason !== null) {
        $this->markTestSkipped($reason);
    }

    ['subscriber' => $subscriber, 'publisher' => $publisher, 'subscribed' => $subscribed] = pubSubStreamLiveFixture(
        $driver,
    );
    $stream = new SseStream(
        subscription: $subscriber->subscribe('room'),
        heartbeatInterval: Duration::fromSeconds(1),
        timeout: Duration::fromSeconds(1),
    );
    $second = null;

    try {
        pubSubStreamLiveCollect($stream);
        $stream->close();
        $subscribed(['room'], present: false);

        $second = $subscriber->subscribe('room');
        $subscribed(['room']);
        $publisher->publish('room', new Message(channel: 'room', payload: 'after-the-stream'));
        $message = pubSubStreamLiveFirstMessage($second);

        expect($message->channel)->toBe('room')
            ->and($message->payload)->toBe('after-the-stream');
    } finally {
        $stream->close();
        $second?->cancel();
    }
})->with(['redis', 'pgsql']);
