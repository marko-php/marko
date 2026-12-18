<?php

declare(strict_types=1);

namespace Marko\Session\File\Tests;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Session\Config\SessionConfig;

/**
 * Builds a SessionConfig for the file driver tests with the shipped session.php values, except that PHP's own garbage
 * collection is off by default.
 */
class SessionConfigFactory
{
    /**
     * @throws InvalidDurationException
     */
    public static function create(
        string $path,
        int $lifetimeMinutes = 120,
        string $cookieName = 'marko_session',
        bool $cookieSecure = true,
        int $gcProbability = 0,
    ): SessionConfig {
        return new SessionConfig(
            driver: 'file',
            lifetime: Durations::ofMinutes($lifetimeMinutes, 'session.lifetime'),
            expireOnClose: false,
            path: $path,
            cookieName: $cookieName,
            cookiePath: '/',
            cookieDomain: '',
            cookieSecure: $cookieSecure,
            cookieHttpOnly: true,
            cookieSameSite: 'lax',
            gcProbability: $gcProbability,
            gcDivisor: 100,
        );
    }
}
