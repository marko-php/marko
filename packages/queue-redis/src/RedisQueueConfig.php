<?php

declare(strict_types=1);

namespace Marko\Queue\Redis;

use Marko\Config\Attributes\ConfigSection;
use Time\Duration;

/**
 * The queue-redis.* config. The reservation timeout is not here: the driver uses the queue's
 * retry_after (queue.queues.<name>.retry_after, else queue.retry_after).
 */
#[ConfigSection('queue-redis')]
readonly class RedisQueueConfig
{
    /**
     * @param string $connection The marko/redis connection name (a key of redis.connections)
     * @param string $prefix Prepended to every key the driver writes
     * @param Duration $blockFor How long a blocking pop waits for a job to arrive; zero turns blocking pops off.
     *                           The config value is in seconds.
     */
    public function __construct(
        public string $connection,
        public string $prefix,
        public Duration $blockFor,
    ) {}
}
