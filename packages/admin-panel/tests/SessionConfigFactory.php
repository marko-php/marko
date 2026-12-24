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
            Durations::ofMinutes(120, 'session.lifetime'),
            false,
            'storage/sessions',
            'marko_session',
            '/',
            '',
            true,
            true,
            'lax',
            2,
            100,
        );
    }
}
