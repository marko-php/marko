<?php

declare(strict_types=1);

use Marko\PageCache\CachePolicy;
use Time\Duration;

it('builds a cache policy from ttl and tags', function (): void {
    $policy = new CachePolicy(Duration::fromSeconds(3600), ['product', 'listing']);

    expect($policy->ttl)->toEqual(Duration::fromSeconds(3600))
        ->and($policy->tags)->toBe(['product', 'listing']);
});

it('accepts an empty tags array on a cache policy', function (): void {
    $policy = new CachePolicy(Duration::fromSeconds(60), []);

    expect($policy->tags)->toBeEmpty();
});

it('defaults to no query parameters in the key and stores an allowlist when given', function (): void {
    expect(new CachePolicy(Duration::fromSeconds(60), [])->queryParams)->toBe([])
        ->and(new CachePolicy(Duration::fromSeconds(60), [], ['page'])->queryParams)->toBe(
            ['page'],
        );
});
