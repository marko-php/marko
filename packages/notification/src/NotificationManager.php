<?php

declare(strict_types=1);

namespace Marko\Notification;

use Closure;
use Marko\Notification\Contracts\BatchChannelInterface;
use Marko\Notification\Contracts\ChannelInterface;
use Marko\Notification\Exceptions\NotificationException;

class NotificationManager
{
    /** @var array<string, ChannelInterface|(Closure(): ChannelInterface)> */
    private array $channels = [];

    /** @var array<string, bool> */
    private array $batchChannels = [];

    /**
     * Register a notification channel by name.
     *
     * A closure is called again each time the channel is resolved and its result is not kept, so
     * use one when building the channel opens a connection: a queue worker lives for hours, and a
     * cached channel would hold one connection until the server drops it.
     *
     * A channel that sends in batches is queued as one job for all its recipients, so queue() must know
     * it without building the channel. An object that implements BatchChannelInterface is known as one.
     * For a closure, pass $batch: true when it builds a BatchChannelInterface.
     *
     * @param ChannelInterface|(Closure(): ChannelInterface) $channel
     */
    public function register(
        string $name,
        ChannelInterface|Closure $channel,
        bool $batch = false,
    ): void {
        $this->channels[$name] = $channel;
        $this->batchChannels[$name] = $batch
            || $channel instanceof BatchChannelInterface;
    }

    /**
     * Resolve a registered channel by name.
     *
     * @throws NotificationException When channel name is not registered, or was registered as a batch channel but is not one
     */
    public function channel(
        string $name,
    ): ChannelInterface {
        if (!isset($this->channels[$name])) {
            throw NotificationException::unknownChannel($name);
        }

        $channel = $this->channels[$name];
        $channel = $channel instanceof Closure ? $channel() : $channel;

        if (
            $this->batchChannels[$name]
            && !$channel instanceof BatchChannelInterface
        ) {
            throw NotificationException::notABatchChannel(channel: $name, class: $channel::class);
        }

        return $channel;
    }

    /**
     * Check whether a channel sends in batches, without building it.
     *
     * @throws NotificationException When channel name is not registered
     */
    public function isBatchChannel(
        string $name,
    ): bool {
        if (!isset($this->batchChannels[$name])) {
            throw NotificationException::unknownChannel($name);
        }

        return $this->batchChannels[$name];
    }

    /**
     * Check whether a channel is registered.
     */
    public function hasChannel(
        string $name,
    ): bool {
        return isset($this->channels[$name]);
    }

    /**
     * Get all registered channel names.
     *
     * @return array<string>
     */
    public function getRegisteredChannels(): array
    {
        return array_keys($this->channels);
    }
}
