<?php

declare(strict_types=1);

namespace Marko\RateLimiter\Contracts;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\RateLimiter\RateLimitResult;
use Time\Duration;

interface RateLimiterInterface
{
    /**
     * Attempt to perform an action, incrementing the attempt count.
     *
     * @param string   $key         The rate limit key (e.g., client IP)
     * @param int      $maxAttempts Maximum number of attempts allowed
     * @param Duration $decay       Time window before attempts reset
     *
     * @throws InvalidDurationException
     */
    public function attempt(
        string $key,
        int $maxAttempts,
        Duration $decay,
    ): RateLimitResult;

    /**
     * Check if the key has exceeded the maximum attempts without incrementing.
     *
     * @param string $key         The rate limit key
     * @param int    $maxAttempts Maximum number of attempts allowed
     */
    public function tooManyAttempts(
        string $key,
        int $maxAttempts,
    ): bool;

    /**
     * Clear the rate limit for a given key.
     *
     * @param string $key The rate limit key to clear
     */
    public function clear(
        string $key,
    ): void;
}
