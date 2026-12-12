<?php

declare(strict_types=1);

namespace Marko\Queue;

use Marko\Queue\Exceptions\QueueException;
use Time\Duration;

/**
 * What to do with a job after an attempt that threw or asked to be released: release it for another
 * attempt after $delay, or fail it for good because of $failure.
 */
readonly class RetryDecision
{
    private function __construct(
        public ?Duration $delay,
        public ?QueueException $failure,
    ) {}

    /**
     * @throws QueueException When the delay is negative
     */
    public static function release(
        Duration $delay,
    ): self {
        if ($delay->negative) {
            throw QueueException::invalidRetryDelay($delay);
        }

        return new self($delay, null);
    }

    public static function fail(
        QueueException $failure,
    ): self {
        return new self(null, $failure);
    }

    public function shouldRelease(): bool
    {
        return $this->failure === null;
    }
}
