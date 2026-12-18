<?php

declare(strict_types=1);

namespace Marko\RateLimiter\Config;

use Marko\Config\Attributes\ConfigKey;
use Marko\Config\Attributes\ConfigSection;
use Marko\RateLimiter\Exceptions\ClientIpException;
use Time\Duration;

#[ConfigSection('ratelimiter')]
readonly class RateLimiterConfig
{
    /**
     * @param Duration $defaultDecay The window of the default limit; the config value is in seconds
     * @param int $ipv6Prefix The network prefix length IPv6 clients are bucketed by (1-128)
     *
     * @throws ClientIpException
     */
    public function __construct(
        public int $defaultMaxAttempts,
        #[ConfigKey('default_decay_seconds')] public Duration $defaultDecay,
        public int $ipv6Prefix,
    ) {
        if (
            $ipv6Prefix < 1
            || $ipv6Prefix > 128
        ) {
            throw ClientIpException::invalidIpv6Prefix($ipv6Prefix);
        }
    }
}
