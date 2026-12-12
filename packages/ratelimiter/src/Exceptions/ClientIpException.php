<?php

declare(strict_types=1);

namespace Marko\RateLimiter\Exceptions;

use Marko\Core\Exceptions\MarkoException;

class ClientIpException extends MarkoException
{
    public static function missingRemoteAddr(): self
    {
        return new self(
            message: 'Cannot resolve client IP: REMOTE_ADDR is absent',
            context: 'While resolving client IP for rate limiting',
            suggestion: 'Ensure the request has a REMOTE_ADDR set (this is unavailable in CLI contexts)',
        );
    }

    public static function invalidIpv6Prefix(
        int $prefix,
    ): self {
        return new self(
            message: "ratelimiter.ipv6_prefix must be between 1 and 128, got $prefix",
            context: 'While bucketing an IPv6 client address for rate limiting',
            suggestion: 'Set ratelimiter.ipv6_prefix to 64 (one subscriber network, the default) or 128 to key by the full address',
        );
    }
}
