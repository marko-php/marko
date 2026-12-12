<?php

declare(strict_types=1);

namespace Marko\PubSub;

use Marko\PubSub\Exceptions\PubSubException;

interface PublisherInterface
{
    /**
     * Publish a message to a channel.
     *
     * @throws PubSubException When the server cannot be reached
     */
    public function publish(
        string $channel,
        Message $message,
    ): void;
}
