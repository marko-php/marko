<?php

declare(strict_types=1);

namespace Marko\PubSub;

use Marko\PubSub\Exceptions\PubSubException;

interface SubscriberInterface
{
    /**
     * Subscribe to one or more channels.
     *
     * @throws PubSubException When the server cannot be reached
     */
    public function subscribe(string ...$channels): Subscription;

    /**
     * Subscribe to one or more channel patterns.
     *
     * @throws PubSubException When the server cannot be reached
     */
    public function psubscribe(string ...$patterns): Subscription;
}
