<?php

declare(strict_types=1);

namespace Marko\Cache\Memory\Driver;

use Marko\Cache\AbstractInMemoryCache;
use Marko\Cache\CacheOperations;
use Marko\Cache\Config\CacheConfig;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Exceptions\InvalidDurationException;
use Psr\Clock\ClockInterface;
use Time\Duration;

/**
 * In-memory array cache driver.
 *
 * Stores cache data in memory, in one instance shared by the whole
 * application. The data lives as long as the PHP process: one request
 * under PHP-FPM, every request in a long-running worker. It is never
 * shared between processes and is lost when the process ends - use
 * cache-file or cache-redis for persistent caching.
 *
 * Ideal for:
 * - Development and testing
 * - Single-request caching (e.g., avoiding duplicate queries)
 * - Environments where file/redis are unavailable
 */
class ArrayCacheDriver extends AbstractInMemoryCache
{
    public function __construct(
        private readonly CacheConfig $config,
        ClockInterface $clock,
        CacheOperations $operations,
    ) {
        parent::__construct($clock, $operations);
    }

    /**
     * @throws ConfigNotFoundException|InvalidDurationException
     */
    protected function defaultTtl(): Duration
    {
        return $this->config->defaultTtl();
    }
}
