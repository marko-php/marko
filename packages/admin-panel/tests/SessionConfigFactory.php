<?php

declare(strict_types=1);

namespace Marko\AdminPanel\Tests;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Session\Config\SessionConfig;

/**
 * Builds a SessionConfig with the shipped session.php values, for the CSRF cookie of the login tests.
 */
class SessionConfigFactory
{
    /**
     * @throws InvalidDurationException
     */
    public static function create(): SessionConfig
    {
        return new SessionConfig(
            driver: 'file',
            lifetime: Durations::ofMinutes(120, 'session.lifetime'),
            expireOnClose: false,
            path: 'storage/sessions',
            cookieName: 'marko_session',
            cookiePath: '/',
            cookieDomain: '',
            cookieSecure: true,
            cookieHttpOnly: true,
            cookieSameSite: 'lax',
            gcProbability: 2,
            gcDivisor: 100,
        );
    }
}
