<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\RateLimiter\ClientIpKeyResolver;
use Marko\RateLimiter\Contracts\RateLimiterInterface;
use Marko\RateLimiter\Contracts\RateLimitKeyResolverInterface;
use Marko\RateLimiter\RateLimiter;
use Marko\Routing\Exceptions\TrustedProxyException;

return [
    'bindings' => [
        RateLimiterInterface::class => RateLimiter::class,
        RateLimitKeyResolverInterface::class => ClientIpKeyResolver::class,
    ],
    // The proxy list moved to routing.trusted_proxies. An app that still lists proxies here would
    // start without them and count every visitor behind a proxy as one, so it must not boot.
    'boot' => static function (ConfigRepositoryInterface $config): void {
        if (
            $config->has('ratelimiter.trusted_proxies')
            && $config->get('ratelimiter.trusted_proxies') !== []
        ) {
            throw TrustedProxyException::movedKey('ratelimiter.trusted_proxies');
        }
    },
];
