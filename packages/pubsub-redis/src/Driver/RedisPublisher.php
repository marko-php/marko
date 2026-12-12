<?php

declare(strict_types=1);

namespace Marko\PubSub\Redis\Driver;

use Amp\Redis\Connection\RedisConnectionException;
use Amp\Redis\RedisException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\PubSub\Exceptions\PubSubException;
use Marko\PubSub\Message;
use Marko\PubSub\PublisherInterface;
use Marko\PubSub\PubSubConfig;
use Marko\PubSub\Redis\RedisPubSubConnection;

readonly class RedisPublisher implements PublisherInterface
{
    public function __construct(
        private RedisPubSubConnection $connection,
        private PubSubConfig $config,
    ) {}

    /**
     * @throws ConfigNotFoundException|PubSubException|RedisException
     */
    public function publish(
        string $channel,
        Message $message,
    ): void {
        $prefixed = $this->config->prefix() . $channel;

        try {
            $this->connection->client()->publish($prefixed, $message->payload);
        } catch (RedisConnectionException $exception) {
            throw $this->connection->connectionFailed($exception);
        }
    }
}
