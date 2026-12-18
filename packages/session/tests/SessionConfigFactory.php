<?php

declare(strict_types=1);

namespace Marko\Session\Tests;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Session\Config\SessionConfig;

/**
 * Builds a SessionConfig for tests; every value defaults to the shipped session.php one except the driver and path.
 */
class SessionConfigFactory
{
    /**
     * @throws InvalidDurationException
     */
    public static function create(
        string $driver = 'array',
        int $lifetimeMinutes = 120,
        bool $expireOnClose = false,
        string $path = '/tmp',
        string $cookieName = 'marko_session',
        string $cookiePath = '/',
        string $cookieDomain = '',
        bool $cookieSecure = true,
        bool $cookieHttpOnly = true,
        string $cookieSameSite = 'lax',
        int $gcProbability = 2,
        int $gcDivisor = 100,
    ): SessionConfig {
        return new SessionConfig(
            driver: $driver,
            lifetime: Durations::ofMinutes($lifetimeMinutes, 'session.lifetime'),
            expireOnClose: $expireOnClose,
            path: $path,
            cookieName: $cookieName,
            cookiePath: $cookiePath,
            cookieDomain: $cookieDomain,
            cookieSecure: $cookieSecure,
            cookieHttpOnly: $cookieHttpOnly,
            cookieSameSite: $cookieSameSite,
            gcProbability: $gcProbability,
            gcDivisor: $gcDivisor,
        );
    }
}
