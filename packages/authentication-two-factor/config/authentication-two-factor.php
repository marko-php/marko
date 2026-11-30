<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    /*
    |--------------------------------------------------------------------------
    | Issuer
    |--------------------------------------------------------------------------
    |
    | The name authenticator apps show next to the account, usually your app
    | name. It is written into the otpauth:// provisioning URI. Required:
    | enabling two-factor throws while it is not set.
    |
    */
    'issuer' => Env::nullableString('TWO_FACTOR_ISSUER'),

    /*
    |--------------------------------------------------------------------------
    | Setup Route
    |--------------------------------------------------------------------------
    |
    | Where RequireTwoFactorMiddleware redirects a browser request from a user
    | who has not confirmed two-factor yet. JSON requests get a 403 instead.
    |
    */
    'setup_route' => '/two-factor/setup',

    /*
    |--------------------------------------------------------------------------
    | Recovery Codes
    |--------------------------------------------------------------------------
    |
    | How many single-use recovery codes enable() and
    | regenerateRecoveryCodes() issue. Must be 1 or more.
    |
    */
    'recovery_code_count' => 8,

    /*
    |--------------------------------------------------------------------------
    | Challenge Throttling
    |--------------------------------------------------------------------------
    |
    | A pending user may try max_attempts codes within decay_seconds before
    | TwoFactorChallenge::verify() throws TooManyTwoFactorAttemptsException
    | (429 with Retry-After). Counted per guard and user through
    | marko/ratelimiter. Both must be 1 or more.
    |
    */
    'throttle' => [
        'max_attempts' => 5,
        'decay_seconds' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Lockout
    |--------------------------------------------------------------------------
    |
    | After max_failed_attempts wrong codes in a row for one guard and user,
    | the pending login is cancelled and codes are refused for lockout_seconds,
    | even after the password step is repeated. Each further lockout doubles
    | the time, up to max_lockout_seconds. Only a correct code resets the
    | count and the doubling. Counted in the cache per guard and user, so it
    | outlasts the throttle window above. Only someone who knows the password
    | can trigger a lockout; listen for TwoFactorLockedOutEvent to tell the
    | user. All three must be 1 or more.
    |
    */
    'lockout' => [
        'max_failed_attempts' => 5,
        'lockout_seconds' => 900,
        'max_lockout_seconds' => 86400,
    ],
];
