<?php

declare(strict_types=1);

namespace Marko\Session\Database\Tests;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Session\Config\SessionConfig;

/**
 * Builds a SessionConfig for the database driver tests with the shipped session.php values, except for an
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
            Durations::ofMinutes($lifetimeMinutes, 'session.lifetime'),
            false,
            '',
            'marko_session',
            '/',
            '',
            true,
            true,
            'lax',
            0,
            100,
        );
    }
}
