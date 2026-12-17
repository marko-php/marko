<?php

declare(strict_types=1);

namespace Marko\Testing\Fake\RateLimiter;

use Time\Duration;

/**
 * One call to FakeRateLimiter::attempt() and what it answered.
 */
readonly class RecordedAttempt
{
    public function __construct(
        public string $key,
        public int $maxAttempts,
        public Duration $decay,
        public bool $allowed,
    ) {}
}
