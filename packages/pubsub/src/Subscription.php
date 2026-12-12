<?php

declare(strict_types=1);

namespace Marko\PubSub;

use Generator;
use IteratorAggregate;
use Marko\PubSub\Exceptions\PubSubException;
use Time\Duration;

/**
 * @extends IteratorAggregate<int, Message>
 */
interface Subscription extends IteratorAggregate
{
    /**
     * With $idleAfter, yields null each time that long passes without a message.
     * Without it, yields only messages.
     *
     * @throws PubSubException When the server cannot be reached, as a driver may connect only when the iteration starts
     *
     * @return ($idleAfter is null ? Generator<int, Message> : Generator<int, Message|null>)
     */
    public function getIterator(
        ?Duration $idleAfter = null,
    ): Generator;

    /**
     * Cancel the subscription.
     */
    public function cancel(): void;
}
