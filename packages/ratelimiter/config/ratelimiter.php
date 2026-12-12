<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Default Limits
    |--------------------------------------------------------------------------
    |
    | Applied by RateLimitMiddleware to any route without a #[RateLimit]
    | attribute, and to any limit a #[RateLimit] attribute leaves unset:
    | at most default_max_attempts requests per default_decay_seconds
    | window, per route and client.
    |
    */
    'default_max_attempts' => 60,
    'default_decay_seconds' => 60,

    /*
    |--------------------------------------------------------------------------
    | IPv6 Prefix
    |--------------------------------------------------------------------------
    |
    | IPv6 clients are rate limited per network rather than per address: one
    | subscriber usually holds a whole /64, so keying by the full address
    | would let a client rotate through 2^64 fresh buckets. Set to 128 to key
    | by the full address, or lower (e.g. 56, 48) to group wider allocations.
    |
    */
    'ipv6_prefix' => 64,
];
