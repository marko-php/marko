<?php

declare(strict_types=1);

namespace Marko\Testing\Fake;

use Marko\Cache\AbstractInMemoryCache;
use Marko\Cache\Exceptions\InvalidKeyException;
use Marko\Clock\SystemClock;
use Marko\Testing\Exceptions\AssertionFailedException;
use Marko\Testing\Http\AssertionCounter;
use Psr\Clock\ClockInterface;
use Time\Duration;

/**
 * An in-memory cache for tests that needs no module or config.
 *
 * Pass a FakeClock to test expiry.
 */
class FakeCache extends AbstractInMemoryCache
{
    public function __construct(
        ?ClockInterface $clock = null,
        private readonly ?Duration $defaultTtl = null,
    ) {
        parent::__construct($clock ?? new SystemClock());
    }

    /**
     * @param (callable(mixed): bool)|null $callback
     *
     * @throws AssertionFailedException|InvalidKeyException
     */
    public function assertPut(
        string $key,
        ?callable $callback = null,
    ): void {
        if (!$this->has($key)) {
            throw AssertionFailedException::expectedCacheKey(key: $key, keys: $this->liveKeys());
        }

        $value = $this->get($key);

        if (
            $callback !== null
            && !$callback($value)
        ) {
            throw AssertionFailedException::unexpectedCacheValue(key: $key, value: $value);
        }

        AssertionCounter::passed();
    }

    /**
     * @throws AssertionFailedException|InvalidKeyException
     */
    public function assertMissing(
        string $key,
    ): void {
        if ($this->has($key)) {
            throw AssertionFailedException::unexpectedCacheKey(key: $key, keys: $this->liveKeys());
        }

        AssertionCounter::passed();
    }

    protected function defaultTtl(): Duration
    {
        return $this->defaultTtl ?? Duration::fromSeconds(0);
    }
}
