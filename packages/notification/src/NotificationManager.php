<?php

declare(strict_types=1);

namespace Marko\Notification;

use Closure;
use Marko\Notification\Contracts\ChannelInterface;
use Marko\Notification\Exceptions\NotificationException;

class NotificationManager
{
    /** @var array<string, ChannelInterface|(Closure(): ChannelInterface)> */
    private array $channels = [];

    /**
     * Register a notification channel by name.
     *
     * A closure is called again each time the channel is resolved and its result is not kept, so
     * use one when building the channel opens a connection: a queue worker lives for hours, and a
     * cached channel would hold one connection until the server drops it.
     *
     * @param ChannelInterface|(Closure(): ChannelInterface) $channel
     */
    public function register(
        string $name,
        ChannelInterface|Closure $channel,
    ): void {
        $this->channels[$name] = $channel;
    }

    /**
     * Resolve a registered channel by name.
     *
     * @throws NotificationException When channel name is not registered
     */
    public function channel(
        string $name,
    ): ChannelInterface {
        if (!isset($this->channels[$name])) {
            throw NotificationException::unknownChannel($name);
        }

        $channel = $this->channels[$name];

        return $channel instanceof Closure ? $channel() : $channel;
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
