<?php

declare(strict_types=1);

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\PubSub\Message;
use Marko\PubSub\Subscription;
use Marko\Sse\Exceptions\SseException;
use Marko\Sse\SseEvent;
use Marko\Sse\SseStream;
use Marko\Testing\Fake\FakeClock;
use Time\Duration;

describe('SseStream', function (): void {
    it(
        'rejects a negative heartbeat, timeout or poll interval when the stream is built',
        function (string $argument): void {
            expect(fn (): SseStream => new SseStream(
                ...[
                    'dataProvider' => fn (): array => [],
                    $argument => Duration::fromSeconds(1)->negate(),
                ],
            ))->toThrow(InvalidDurationException::class);
        },
    )->with(['heartbeatInterval', 'timeout', 'pollInterval']);

    it('reports the stream timeout as a Duration', function (): void {
        $stream = new SseStream(dataProvider: fn (): array => [], timeout: Duration::fromSeconds(42));

        expect($stream->timeout())->toEqual(Duration::fromSeconds(42));
    });

    it('falls back to the default timeout Duration of 300 seconds when none is given', function (): void {
        $stream = new SseStream(dataProvider: fn (): array => []);

        expect($stream->timeout())->toEqual(Duration::fromSeconds(300));
    });

    it('creates SseStream with subscription parameter', function (): void {
        $subscription = new class () implements Subscription
        {
            public function getIterator(
                ?Duration $idleAfter = null,
            ): Generator {
                yield new Message(channel: 'test', payload: 'hello');
            }

            public function cancel(): void {}
        };

        $stream = new SseStream(subscription: $subscription);

        expect($stream)->toBeInstanceOf(SseStream::class);
    });

    it('iterates subscription messages as formatted SSE events', function (): void {
        $subscription = new class () implements Subscription
        {
            public function getIterator(
                ?Duration $idleAfter = null,
            ): Generator {
                yield new Message(channel: 'test', payload: 'hello');
                yield new Message(channel: 'test', payload: 'world');
            }

            public function cancel(): void {}
        };

        $stream = new SseStream(subscription: $subscription, timeout: Duration::fromSeconds(300));
        $chunks = iterator_to_array($stream);

        expect($chunks)->toHaveCount(2);
    });

    it('converts Message payload to SseEvent data field', function (): void {
        $subscription = new class () implements Subscription
        {
            public function getIterator(
                ?Duration $idleAfter = null,
            ): Generator {
                yield new Message(channel: 'test', payload: 'my-payload');
            }

            public function cancel(): void {}
        };

        $stream = new SseStream(subscription: $subscription);
        $chunks = iterator_to_array($stream);

        expect($chunks[0])->toContain("data: my-payload\n");
    });

    it('uses Message channel as SseEvent event field', function (): void {
        $subscription = new class () implements Subscription
        {
            public function getIterator(
                ?Duration $idleAfter = null,
            ): Generator {
                yield new Message(channel: 'my-channel', payload: 'data');
            }

            public function cancel(): void {}
        };

        $stream = new SseStream(subscription: $subscription);
        $chunks = iterator_to_array($stream);

        expect($chunks[0])->toContain("event: my-channel\n");
    });

    it('maintains existing dataProvider behavior unchanged', function (): void {
        $stream = new SseStream(
            dataProvider: fn (): array => [new SseEvent(data: 'legacy', event: 'update')],
            timeout: Duration::fromSeconds(0),
        );

        $chunks = iterator_to_array($stream);

        expect($chunks)->toHaveCount(1)
            ->and($chunks[0])->toContain("data: legacy\n")
            ->and($chunks[0])->toContain("event: update\n");
    });

    it('throws SseException when both dataProvider and subscription are provided', function (): void {
        $subscription = new class () implements Subscription
        {
            public function getIterator(
                ?Duration $idleAfter = null,
            ): Generator {
                yield new Message(channel: 'test', payload: 'hello');
            }

            public function cancel(): void {}
        };

        expect(fn () => new SseStream(
            dataProvider: fn (): array => [],
            subscription: $subscription,
        ))->toThrow(SseException::class);
    });

    it('throws SseException when neither dataProvider nor subscription is provided', function (): void {
        expect(fn () => new SseStream())->toThrow(SseException::class);
    });

    it('yields formatted events from data provider', function (): void {
        $stream = new SseStream(
            dataProvider: fn (): array => [new SseEvent(data: 'hello', event: 'message', id: '1')],
            timeout: Duration::fromSeconds(0),
        );

        $chunks = iterator_to_array($stream);

        expect($chunks)->toHaveCount(1)
            ->and($chunks[0])->toContain("data: hello\n");
    });

    it('yields heartbeat comment when no events and heartbeat interval elapsed', function (): void {
        $stream = new SseStream(
            dataProvider: fn (): array => [],
            heartbeatInterval: Duration::fromSeconds(0),
            timeout: Duration::fromSeconds(0),
        );

        $chunks = iterator_to_array($stream);

        expect($chunks)->toHaveCount(1)
            ->and($chunks[0])->toBe(": keepalive\n\n");
    });

    it('stops iteration after timeout', function (): void {
        $callCount = 0;
        $stream = new SseStream(
            dataProvider: function () use (&$callCount): array {
                $callCount++;

                return [new SseEvent(data: "event-$callCount")];
            },
            timeout: Duration::fromSeconds(0),
        );

        $chunks = iterator_to_array($stream);

        // With timeout: Duration::fromSeconds(0), only 1 tick runs
        expect($chunks)->toHaveCount(1);
    });

    it('yields events from multiple data provider calls across ticks', function (): void {
        $callCount = 0;
        $clock = new FakeClock();
        $stream = new SseStream(
            dataProvider: function () use (&$callCount, $clock): array {
                $callCount++;
                $clock->travel('+1 second');

                return $callCount <= 2
                    ? [new SseEvent(data: "event-$callCount")]
                    : [];
            },
            timeout: Duration::fromSeconds(3),
            pollInterval: Duration::fromSeconds(0),
            clock: $clock,
        );

        $chunks = array_values(array_filter(
            iterator_to_array($stream),
            fn (string $chunk): bool => str_starts_with($chunk, 'data:'),
        ));

        expect($chunks)->toBe(["data: event-1\n\n", "data: event-2\n\n"]);
    });

    it('does not yield heartbeat when events were sent within interval', function (): void {
        $stream = new SseStream(
            dataProvider: fn (): array => [new SseEvent(data: 'test')],
            heartbeatInterval: Duration::fromSeconds(60),  // 60s interval - won't trigger
            timeout: Duration::fromSeconds(0),
        );

        $chunks = iterator_to_array($stream);

        $heartbeats = array_filter(
            $chunks,
            fn (string $chunk): bool => str_starts_with($chunk, ': keepalive'),
        );

        expect($heartbeats)->toBeEmpty();
    });

    it('yields no output when data provider returns empty and heartbeat not due', function (): void {
        $stream = new SseStream(
            dataProvider: fn (): array => [],
            heartbeatInterval: Duration::fromSeconds(60),  // 60s - won't trigger immediately
            timeout: Duration::fromSeconds(0),
        );

        $chunks = iterator_to_array($stream);

        expect($chunks)->toBeEmpty();
    });

    it('yields a formatted event for each message from the subscription', function (): void {
        $subscription = new class () implements Subscription
        {
            public function getIterator(
                ?Duration $idleAfter = null,
            ): Generator {
                yield new Message(channel: 'news', payload: 'hello');
                yield new Message(channel: 'news', payload: 'world');
            }

            public function cancel(): void {}
        };

        $stream = new SseStream(
            subscription: $subscription,
            timeout: Duration::fromSeconds(300),
            pollInterval: Duration::fromSeconds(0),
        );
        $chunks = iterator_to_array($stream);
        $dataChunks = array_values(array_filter($chunks, fn (string $c): bool => str_starts_with($c, 'event:')));

        expect($dataChunks)->toHaveCount(2)
            ->and($dataChunks[0])->toContain('event: news')
            ->and($dataChunks[1])->toContain('event: news');
    });

    it('stops iterating the subscription once the timeout is exceeded', function (): void {
        $subscription = new class () implements Subscription
        {
            public function getIterator(
                ?Duration $idleAfter = null,
            ): Generator {
                // Yield null (idle) indefinitely — timeout=0 must bound iteration
                while (true) {
                    yield null;
                }
            }

            public function cancel(): void {}
        };

        $stream = new SseStream(
            subscription: $subscription,
            timeout: Duration::fromSeconds(0),
            pollInterval: Duration::fromSeconds(0),
            heartbeatInterval: Duration::fromSeconds(9999),
        );
        $chunks = iterator_to_array($stream);

        // With timeout=0 the stream must terminate (not loop forever)
        // No real messages so we expect only possible heartbeats or empty
        $dataChunks = array_filter($chunks, fn (string $c): bool => str_starts_with($c, 'event:'));

        expect($dataChunks)->toBeEmpty();
    });

    it('emits a keepalive heartbeat when the subscription is idle past the heartbeat interval', function (): void {
        $subscription = new class () implements Subscription
        {
            public function getIterator(
                ?Duration $idleAfter = null,
            ): Generator {
                // Idle ticks then done
                yield null;
                yield null;
            }

            public function cancel(): void {}
        };

        $stream = new SseStream(
            subscription: $subscription,
            timeout: Duration::fromSeconds(300),
            pollInterval: Duration::fromSeconds(0),
            heartbeatInterval: Duration::fromSeconds(0),
        );
        $chunks = iterator_to_array($stream);
        $heartbeats = array_filter($chunks, fn (string $c): bool => str_starts_with($c, ': keepalive'));

        expect($heartbeats)->not->toBeEmpty();
    });

    it('resets the heartbeat timer after a real message is yielded', function (): void {
        $subscription = new class () implements Subscription
        {
            public function getIterator(
                ?Duration $idleAfter = null,
            ): Generator {
                // Real message first
                yield new Message(channel: 'chan', payload: 'ping');
                // Then end immediately
            }

            public function cancel(): void {}
        };

        $stream = new SseStream(
            subscription: $subscription,
            timeout: Duration::fromSeconds(300),
            pollInterval: Duration::fromSeconds(0),
            heartbeatInterval: Duration::fromSeconds(9999),
        );
        $chunks = iterator_to_array($stream);
        $heartbeats = array_filter($chunks, fn (string $c): bool => str_starts_with($c, ': keepalive'));
        $events = array_filter($chunks, fn (string $c): bool => str_starts_with($c, 'event:'));

        // One real event, no heartbeat (heartbeat interval is huge, timer reset by message)
        expect($events)->toHaveCount(1)
            ->and($heartbeats)->toBeEmpty();
    });

    it('cancels the subscription when close is called', function (): void {
        $cancelled = false;

        $subscription = new class ($cancelled) implements Subscription
        {
            public function __construct(
                /** @noinspection PhpPropertyOnlyWrittenInspection - Reference property used to track cancellation */
                private bool &$cancelled,
            ) {}

            public function getIterator(
                ?Duration $idleAfter = null,
            ): Generator {
                yield new Message(channel: 'chan', payload: 'hi');
            }

            public function cancel(): void
            {
                $this->cancelled = true;
            }
        };

        $stream = new SseStream(subscription: $subscription, pollInterval: Duration::fromSeconds(0));
        $stream->close();

        expect($cancelled)->toBeTrue();
    });
});
