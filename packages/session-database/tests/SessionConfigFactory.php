<?php

declare(strict_types=1);

namespace Marko\Session\Database\Tests;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Session\Config\SessionConfig;

/**
 * Builds a SessionConfig for the database driver tests with the shipped session.php values, except for the driver, an
 * empty path and PHP's own garbage collection, which is off.
 */
class SessionConfigFactory
{
    /**
     * @throws InvalidDurationException
     */
    public static function create(
        int $lifetimeMinutes = 120,
    ): SessionConfig {
        return new SessionConfig(
            driver: 'database',
            lifetime: Durations::ofMinutes($lifetimeMinutes, 'session.lifetime'),
            expireOnClose: false,
            path: '',
            cookieName: 'marko_session',
            cookiePath: '/',
            cookieDomain: '',
            cookieSecure: true,
            cookieHttpOnly: true,
            cookieSameSite: 'lax',
            gcProbability: 0,
            gcDivisor: 100,
        );
    }
}
