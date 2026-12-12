<?php

declare(strict_types=1);

namespace Marko\RateLimiter;

use Time\Duration;

readonly class RateLimitResult
{
    public function __construct(
        private bool $allowed,
        private int $remaining,
        private ?Duration $retryAfter = null,
    ) {}

    public function allowed(): bool
    {
        return $this->allowed;
    }

    public function remaining(): int
    {
        return $this->remaining;
    }

    public function retryAfter(): ?Duration
    {
        return $this->retryAfter;
    }
}
