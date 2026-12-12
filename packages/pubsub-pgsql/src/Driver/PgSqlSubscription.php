<?php

declare(strict_types=1);

namespace Marko\PubSub\PgSql\Driver;

use Amp\CancelledException;
use Amp\Pipeline\Pipeline;
use Amp\Postgres\PostgresListener;
use Amp\Postgres\PostgresNotification;
use Amp\TimeoutCancellation;
use Generator;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\PubSub\Message;
use Marko\PubSub\Subscription;
use Time\Duration;

readonly class PgSqlSubscription implements Subscription
{
    /**
     * @param PostgresListener[] $listeners
     */
    public function __construct(
        private array $listeners,
        private string $prefix,
    ) {}

    /**
     * Reads every listener at once, so a quiet channel never holds up a busy one.
     *
     * With $idleAfter, yields null each time that long passes without a message.
     *
     * @throws InvalidDurationException
     */
    public function getIterator(
        ?Duration $idleAfter = null,
    ): Generator {
        $seconds = $idleAfter === null ? null : Durations::toFloatSeconds($idleAfter);
        $iterator = Pipeline::merge($this->listeners)->getIterator();

        try {
            while (true) {
                try {
                    $hasNotification = $iterator->continue(
                        $seconds === null ? null : new TimeoutCancellation($seconds),
                    );
                } catch (CancelledException) {
                    yield null;

                    continue;
                }

                if (!$hasNotification) {
                    return;
                }

                /** @var PostgresNotification $notification */
                $notification = $iterator->getValue();

                yield new Message(
                    channel: substr($notification->channel, strlen($this->prefix)),
                    payload: $notification->payload,
                );
            }
        } finally {
            $iterator->dispose();
        }
    }

    public function cancel(): void
    {
        foreach ($this->listeners as $listener) {
            $listener->unlisten();
        }
    }
}
