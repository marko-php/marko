<?php

declare(strict_types=1);

namespace Marko\Sse;

use Closure;
use Generator;
use IteratorAggregate;
use JsonException;
use Marko\Clock\SystemClock;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\PubSub\Subscription;
use Marko\Sse\Exceptions\SseException;
use Psr\Clock\ClockInterface;
use Time\Duration;

readonly class SseStream implements IteratorAggregate
{
    private const int DEFAULT_HEARTBEAT_SECONDS = 15;

    private const int DEFAULT_TIMEOUT_SECONDS = 300;

    private const int DEFAULT_POLL_SECONDS = 1;

    private Duration $timeout;

    private int $heartbeatSeconds;

    private int $pollSeconds;

    private int $timeoutSeconds;

    /**
     * @param ClockInterface $clock Measures the heartbeat interval and timeout; pass a FakeClock in tests
     * @throws SseException|InvalidDurationException
     */
    public function __construct(
        private ?Closure $dataProvider = null,
        private ?Subscription $subscription = null,
        ?Duration $heartbeatInterval = null,
        ?Duration $timeout = null,
        ?Duration $pollInterval = null,
        private ClockInterface $clock = new SystemClock(),
    ) {
        $this->heartbeatSeconds = Durations::toSeconds(
            $heartbeatInterval ?? Duration::fromSeconds(self::DEFAULT_HEARTBEAT_SECONDS),
        );
        $this->pollSeconds = Durations::toSeconds(
            $pollInterval ?? Duration::fromSeconds(self::DEFAULT_POLL_SECONDS),
        );
        $this->timeout = $timeout ?? Duration::fromSeconds(self::DEFAULT_TIMEOUT_SECONDS);
        $this->timeoutSeconds = Durations::toSeconds($this->timeout);

        if (
            $this->dataProvider !== null
            && $this->subscription !== null
        ) {
            throw SseException::ambiguousSource();
        }

        if (
            $this->dataProvider === null
            && $this->subscription === null
        ) {
            throw SseException::noSource();
        }
    }

    /**
     * Maximum stream duration.
     */
    public function timeout(): Duration
    {
        return $this->timeout;
    }

    public function close(): void
    {
        $this->subscription?->cancel();
    }

    /**
     * @return Generator<int, string>
     * @throws JsonException
     */
    public function getIterator(): Generator
    {
        if ($this->subscription !== null) {
            yield from $this->iterateSubscription();

            return;
        }

        yield from $this->iterateDataProvider();
    }

    /**
     * @return Generator<int, string>
     * @throws JsonException
     */
    private function iterateSubscription(): Generator
    {
        $startTime = $this->now();
        $lastActivity = $this->now();
        $iterator = $this->subscription->getIterator();
        $iterator->rewind();

        while ($iterator->valid()) {
            if ($this->now() - $startTime >= $this->timeoutSeconds) {
                return;
            }

            $message = $iterator->current();

            if ($message !== null) {
                $event = new SseEvent(
                    data: $message->payload,
                    event: $message->channel,
                );
                yield $event->format();
                $lastActivity = $this->now();
            } else {
                if ($this->now() - $lastActivity >= $this->heartbeatSeconds) {
                    yield ": keepalive\n\n";
                    $lastActivity = $this->now();
                }

                sleep($this->pollSeconds);
            }

            $iterator->next();
        }
    }

    /**
     * @return Generator<int, string>
     * @throws JsonException
     */
    private function iterateDataProvider(): Generator
    {
        $startTime = $this->now();
        $lastHeartbeat = $this->now();

        do {
            $events = ($this->dataProvider)();
            $hasEvents = false;

            foreach ($events as $event) {
                yield $event->format();
                $hasEvents = true;
                $lastHeartbeat = $this->now();
            }

            if (
                !$hasEvents
                && ($this->now() - $lastHeartbeat) >= $this->heartbeatSeconds
            ) {
                yield ": keepalive\n\n";
                $lastHeartbeat = $this->now();
            }

            if ($this->now() - $startTime >= $this->timeoutSeconds) {
                return;
            }

            sleep($this->pollSeconds);
        } while (true);
    }

    /**
     * Current unix time in seconds, read from the injected clock.
     */
    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
