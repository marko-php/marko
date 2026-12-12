<?php

declare(strict_types=1);

use Marko\Routing\Http\OutputStreamer;
use Marko\Sse\SseConnectionLimiter;
use Marko\Sse\SseEvent;
use Marko\Sse\SseStream;
use Marko\Sse\StreamingResponse;
use Marko\Sse\Tests\Support\RecordingCache;
use Marko\Testing\Fake\FakeClock;
use Time\Duration;

/**
 * StreamingResponse whose OutputStreamer leaves the output buffers alone and reports the given
 * abort state, so send() can run inside the test process.
 */
function guardedStreamingResponse(
    SseStream $stream,
    ?SseConnectionLimiter $connectionLimiter,
    bool $aborted = false,
): StreamingResponse {
    $outputStreamer = new class ($aborted) extends OutputStreamer
    {
        public function __construct(
            private readonly bool $aborted,
        ) {}

        public function prepare(): void {}

        public function connectionAborted(): bool
        {
            return $this->aborted;
        }
    };

    return new StreamingResponse(stream: $stream, connectionLimiter: $connectionLimiter)
        ->withOutputStreamer($outputStreamer);
}

function captureSend(
    StreamingResponse $response,
): string {
    ob_start();

    try {
        $response->send();
    } finally {
        $output = (string) ob_get_clean();
    }

    return $output;
}

function singleEventStream(
    ?Closure $onPoll = null,
): SseStream {
    return new SseStream(
        dataProvider: function () use ($onPoll): array {
            if ($onPoll !== null) {
                $onPoll();
            }

            return [new SseEvent(data: 'payload')];
        },
        timeout: Duration::fromSeconds(0),
        pollInterval: Duration::fromSeconds(0),
    );
}

describe('StreamingResponse connection guard', function (): void {
    it('streams without touching the cache when no limiter is given', function (): void {
        expect(captureSend(guardedStreamingResponse(singleEventStream(), null)))->toContain('data: payload');
    });

    it('streams without touching the cache when the limiter is disabled', function (): void {
        $cache = new RecordingCache();
        $limiter = new SseConnectionLimiter(cache: $cache, maxConnections: null, retryAfter: Duration::fromSeconds(5));

        expect(captureSend(guardedStreamingResponse(singleEventStream(), $limiter)))->toContain('data: payload')
            ->and($cache->increments)->toBeEmpty()
            ->and($cache->deletes)->toBeEmpty();
    });

    it('holds a connection slot for the stream timeout plus the grace period', function (): void {
        $cache = new RecordingCache();
        $limiter = new SseConnectionLimiter(cache: $cache, maxConnections: 1, retryAfter: Duration::fromSeconds(5));

        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $stream = new SseStream(
            dataProvider: function () use ($clock): array {
                $clock->travel('+30 seconds');

                return [new SseEvent(data: 'payload')];
            },
            timeout: Duration::fromSeconds(30),
            pollInterval: Duration::fromSeconds(0),
            clock: $clock,
        );

        $output = captureSend(guardedStreamingResponse($stream, $limiter));

        expect($output)->toContain('data: payload')
            ->and($cache->increments[0]['ttl'])->toEqual(
                Duration::fromSeconds(30 + StreamingResponse::SLOT_TTL_GRACE_SECONDS),
            )
            ->and($cache->deletes)->toBe(['sse.connection_slot.0'])
            ->and($cache->values)->toBeEmpty();
    });

    it('releases its slot when the stream throws', function (): void {
        $cache = new RecordingCache();
        $limiter = new SseConnectionLimiter(cache: $cache, maxConnections: 1, retryAfter: Duration::fromSeconds(5));
        $stream = singleEventStream(fn () => throw new RuntimeException('data source failed'));

        expect(fn () => captureSend(guardedStreamingResponse($stream, $limiter)))
            ->toThrow(RuntimeException::class, 'data source failed')
            ->and($cache->deletes)->toBe(['sse.connection_slot.0']);
    });

    it('releases its slot when the client aborts', function (): void {
        $cache = new RecordingCache();
        $limiter = new SseConnectionLimiter(cache: $cache, maxConnections: 1, retryAfter: Duration::fromSeconds(5));

        $output = captureSend(guardedStreamingResponse(singleEventStream(), $limiter, aborted: true));

        expect($output)->not->toContain('data: payload')
            ->and($cache->deletes)->toBe(['sse.connection_slot.0']);
    });

    it('does not stream or release when no slot is free', function (): void {
        $cache = new RecordingCache();
        $limiter = new SseConnectionLimiter(cache: $cache, maxConnections: 1, retryAfter: Duration::fromSeconds(5));
        $limiter->acquire(ttl: Duration::fromSeconds(60));
        $polled = false;

        $output = captureSend(guardedStreamingResponse(singleEventStream(function () use (&$polled): void {
            $polled = true;
        }), $limiter));

        expect($output)->toBe('')
            ->and($polled)->toBeFalse()
            ->and($cache->deletes)->toBeEmpty();
    });

    it('acquires no connection slot and does not stream when the body was omitted', function (): void {
        $cache = new RecordingCache();
        $limiter = new SseConnectionLimiter(cache: $cache, maxConnections: 1, retryAfter: Duration::fromSeconds(5));
        $polled = false;
        $response = guardedStreamingResponse(singleEventStream(function () use (&$polled): void {
            $polled = true;
        }), $limiter)->withoutBody();

        expect(captureSend($response))->toBe('')
            ->and($polled)->toBeFalse()
            ->and($cache->increments)->toBeEmpty()
            ->and($cache->deletes)->toBeEmpty();
    });

    it('writes Retry-After in whole seconds when the connection limit is reached', function (): void {
        $limiter = new SseConnectionLimiter(
            cache: new RecordingCache(),
            maxConnections: 1,
            retryAfter: Duration::fromSeconds(7),
        );
        $response = new StreamingResponse(stream: singleEventStream(), connectionLimiter: $limiter);

        $unavailable = $response->serviceUnavailableResponse();

        expect($unavailable->statusCode())->toBe(503)
            ->and($unavailable->headers())->toBe(['Retry-After' => '7', 'Cache-Control' => 'no-cache'])
            ->and($unavailable->body())->toBe('');
    });
});
