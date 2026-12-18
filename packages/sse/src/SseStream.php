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
use Marko\PubSub\Exceptions\PubSubException;
use Marko\PubSub\Message;
use Marko\PubSub\Subscription;
use Marko\Sse\Exceptions\SseException;
use Psr\Clock\ClockInterface;
use Time\Duration;

/**
 * @implements IteratorAggregate<int, string>
 */
readonly class SseStream implements IteratorAggregate
{
    private const int DEFAULT_HEARTBEAT_SECONDS = 15;

    private const int DEFAULT_TIMEOUT_SECONDS = 300;

    private const int DEFAULT_POLL_SECONDS = 1;

    // How often a subscription stream checks the heartbeat and the timeout while nothing arrives.
    // Fixed because the subscription takes it once per iteration, so it cannot follow the time
    // left, and short so the first tick comes soon when there is a replay to send.
    private const int IDLE_TICK_MILLISECONDS = 250;

    private Duration $timeout;

    private int $heartbeatSeconds;

    private int $pollSeconds;

    private int $timeoutSeconds;

    /**
     * @param ClockInterface $clock Measures the heartbeat interval and timeout; pass a FakeClock in tests
     * @param Closure(Message): SseEvent|null $eventFactory Builds the event for a subscription message, for example to set its id
     * @param Closure(): iterable<SseEvent>|null $replay Returns the events a client missed; called once, after the subscription has started
     * @throws SseException|InvalidDurationException
     */
    public function __construct(
        private ?Closure $dataProvider = null,
        private ?Subscription $subscription = null,
        ?Duration $heartbeatInterval = null,
        ?Duration $timeout = null,
        ?Duration $pollInterval = null,
        private ClockInterface $clock = new SystemClock(),
        private ?Closure $eventFactory = null,
        private ?Closure $replay = null,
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

        if (
            $this->dataProvider !== null
            && $this->eventFactory !== null
        ) {
            throw SseException::requiresSubscription('eventFactory');
        }

        if (
            $this->dataProvider !== null
            && $this->replay !== null
        ) {
            throw SseException::requiresSubscription('replay');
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
     * @throws JsonException|PubSubException|SseException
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
     * @throws JsonException|PubSubException|SseException
     */
    private function iterateSubscription(): Generator
    {
        $startTime = $this->now();
        $lastActivity = $this->now();
        $iterator = $this->subscription->getIterator(Duration::fromMilliseconds(self::IDLE_TICK_MILLISECONDS));
        $iterator->rewind();

        if ($this->replay !== null) {
            foreach (($this->replay)() as $replayed) {
                yield $replayed->format();
                $lastActivity = $this->now();
            }
        }

        while ($iterator->valid()) {
            $message = $iterator->current();

            if ($message !== null) {
                $event = $this->eventFactory !== null
                    ? ($this->eventFactory)($message)
                    : new SseEvent(
                        data: $message->payload,
                        event: $message->channel,
                    );
                yield $event->format();
                $lastActivity = $this->now();
            }

            if ($this->now() - $startTime >= $this->timeoutSeconds) {
                return;
            }

            if (
                $message === null
                && $this->now() - $lastActivity >= $this->heartbeatSeconds
            ) {
                yield ": keepalive\n\n";
                $lastActivity = $this->now();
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
