<?php

declare(strict_types=1);

use Marko\RateLimiter\RateLimitResult;
use Time\Duration;

describe('RateLimitResult', function (): void {
    it('creates allowed result with remaining attempts', function (): void {
        $result = new RateLimitResult(
            true,
            5,
        );

        expect($result->allowed())->toBeTrue()
            ->and($result->remaining())->toBe(5)
            ->and($result->retryAfter())->toBeNull();
    });

    it('creates blocked result with retry after', function (): void {
        $result = new RateLimitResult(
            false,
            0,
            Duration::fromSeconds(30),
        );

        expect($result->allowed())->toBeFalse()
            ->and($result->remaining())->toBe(0)
            ->and($result->retryAfter())->toEqual(Duration::fromSeconds(30));
    });

    it('defaults retry after to null', function (): void {
        $result = new RateLimitResult(
            true,
            10,
        );

        expect($result->retryAfter())->toBeNull();
    });
});
