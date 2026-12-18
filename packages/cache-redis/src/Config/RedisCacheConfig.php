<?php

declare(strict_types=1);

namespace Marko\Cache\Redis\Config;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('cache-redis')]
readonly class RedisCacheConfig
{
    /**
     * @param string $connection The marko/redis connection name (a key of redis.connections) the cache uses
     * @param string $prefix The prefix added to every cache key
     */
    public function __construct(
        public string $connection,
        public string $prefix,
    ) {}
}
