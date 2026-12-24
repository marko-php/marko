<?php

declare(strict_types=1);

namespace Marko\PubSub\Redis\Driver;

use Amp\CancelledException;
use Amp\Pipeline\DisposedException;
use Amp\Pipeline\Pipeline;
use Amp\Redis\Connection\RedisConnectionException;
use Amp\Redis\RedisSubscription as AmphpRedisSubscription;
use Amp\TimeoutCancellation;
use Generator;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\PubSub\Exceptions\PubSubException;
use Marko\PubSub\Message;
use Marko\PubSub\Redis\RedisPubSubConnection;
use Marko\PubSub\Subscription;
use Time\Duration;

readonly class RedisSubscription implements Subscription
{
    /**
     * @param AmphpRedisSubscription[] $amphpSubscriptions
     * @param string[]|null[]          $channels           Channel name per subscription (null for pattern subs)
     * @param string[]|null[]          $patterns           Pattern per subscription (null for channel subs)
     */
    public function __construct(
        private array $amphpSubscriptions,
        private string $prefix,
        private array $channels = [],
        private array $patterns = [],
        private ?RedisPubSubConnection $connection = null,
    ) {}

    /**
     * Reads every channel and pattern at once. All subscriptions of a
     * RedisSubscriber share one connection, and that connection waits for each
     * message to be read before reading the next, so draining the channels one
     * after another would stall every subscription in the process.
     *
     * With $idleAfter, yields null each time that long passes without a message.
     *
     * @throws InvalidDurationException|PubSubException
     */
    public function getIterator(
        ?Duration $idleAfter = null,
    ): Generator {
        $seconds = $idleAfter === null ? null : Durations::toFloatSeconds($idleAfter);
        $sources = [];

        foreach ($this->amphpSubscriptions as $index => $amphpSubscription) {
            $sources[] = Pipeline::fromIterable(fn (): Generator => $this->messages($index, $amphpSubscription));
        }

        $iterator = Pipeline::merge($sources)->getIterator();

        try {
            while (true) {
                try {
                    $hasMessage = $iterator->continue(
                        $seconds === null ? null : new TimeoutCancellation($seconds),
                    );
                } catch (CancelledException) {
                    yield null;

                    continue;
                }

                if (!$hasMessage) {
                    return;
                }

                yield $iterator->getValue();
            }
        } finally {
            $iterator->dispose();
        }
    }

    public function cancel(): void
    {
        foreach ($this->amphpSubscriptions as $amphpSubscription) {
            $amphpSubscription->unsubscribe();
        }
    }

    /**
     * @return Generator<int, Message>
     *
     * @throws PubSubException
     */
    private function messages(
        int $index,
        AmphpRedisSubscription $amphpSubscription,
    ): Generator {
        $pattern = $this->patterns[$index] ?? null;
        $channel = $this->channels[$index] ?? null;

        // cancel() disposes the amphp subscription, which throws into a reader that is waiting
        try {
            if ($pattern !== null) {
                foreach ($amphpSubscription as [$payload, $matchedChannel]) {
                    $strippedChannel = $this->stripPrefix($matchedChannel);
                    yield new Message($strippedChannel, $payload, $pattern);
                }

                return;
            }

            foreach ($amphpSubscription as $payload) {
                yield new Message((string) $channel, $payload);
            }
        } catch (DisposedException) {
            return;
        } catch (RedisConnectionException $exception) {
            throw $this->connection?->connectionFailed($exception)
                ?? PubSubException::connectionFailed(
                    driver: 'redis',
                    reason: $exception->getMessage(),
                    previous: $exception,
                );
        }
    }

    private function stripPrefix(
        string $channel,
    ): string {
        if (
            $this->prefix !== ''
            && str_starts_with($channel, $this->prefix)
        ) {
            return substr($channel, strlen($this->prefix));
        }

        return $channel;
    }
}
