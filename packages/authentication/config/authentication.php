<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | The default guard and provider used for authentication.
    |
    */
    'default' => [
        'guard' => 'session',
        'provider' => 'users',
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Guards define how users are authenticated for each request.
    | Each guard has a driver and a provider. The 'session' driver is
    | built in; the 'token' driver comes from marko/authentication-token.
    | Packages register more drivers with GuardDriverRegistry::extend().
    |
    | A session guard can list login challenges under 'challenges': class
    | names implementing LoginChallengeInterface (e.g. the two-factor
    | package's TwoFactorLoginChallenge). attempt() then holds a user whose
    | password checks out until each required challenge is completed.
    |
    */
    'guards' => [
        'session' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
        'token' => [
            'driver' => 'token',
            'provider' => 'users',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | Providers define where a guard loads its users from. A guard names its
    | provider with its 'provider' key. 'class' names a UserProviderInterface
    | implementation, resolved from the container. A provider without a
    | 'class' uses the app's UserProviderInterface binding.
    |
    | 'persister' names a UserPersisterInterface implementation that saves
    | this provider's users after a feature such as password reset changes
    | them. A provider without a 'persister' uses the app's
    | UserPersisterInterface binding.
    |
    */
    'providers' => [
        'users' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Redirects
    |--------------------------------------------------------------------------
    |
    | 'login' is where AuthMiddleware sends a guest, after remembering the
    | URL they asked for so the login can return them with
    | IntendedUrlInterface::pull(). 'home' is where GuestMiddleware sends a
    | signed-in user. Both are URL paths your app serves. A 'redirectTo'
    | argument set in an app module overrides them.
    |
    */
    'redirects' => [
        'login' => '/login',
        'home' => '/',
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Hashing
    |--------------------------------------------------------------------------
    |
    | Passwords are hashed with bcrypt at 'bcrypt.cost'. To use another
    | algorithm such as Argon2id, install marko/hashing and set HASH_DRIVER:
    | config/hashing.php then governs login passwords and 'bcrypt.cost' here
    | is ignored.
    |
    | The remaining keys are the app-wide password rules that
    | AuthRules::password() builds: at least 'min' characters (1 or more),
    | and optionally an uppercase and a lowercase letter ('mixed_case'), a
    | letter, a number and a symbol. Use the same rule on registration,
    | password change and password reset so the policy never drifts.
    |
    */
    'password' => [
        'bcrypt' => [
            'cost' => 12,
        ],
        'min' => 8,
        'mixed_case' => false,
        'letters' => false,
        'numbers' => false,
        'symbols' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Remember Me
    |--------------------------------------------------------------------------
    |
    | Configuration for "remember me" functionality. The lifetime is in
    | minutes. Each guard writes its own cookie named {prefix}{guard}, e.g.
    | remember_session. Set 'secure' to null to follow the session cookie's
    | secure flag (session.cookie.secure).
    |
    */
    'remember' => [
        'lifetime' => 43200, // 30 days
        'cookie' => [
            'prefix' => 'remember_',
            'path' => '/',
            'domain' => '',
            'secure' => null,
            'http_only' => true,
            'same_site' => 'Lax',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Login Throttling
    |--------------------------------------------------------------------------
    |
    | SessionGuard::attempt() locks out a login identifier (e.g. the email)
    | for one client IP after max_attempts failures within decay_seconds.
    | The first lockout lasts lockout_seconds; each further one doubles, up
    | to max_lockout_seconds. A locked-out attempt throws
    | TooManyLoginAttemptsException (429 with Retry-After). Counters live in
    | the cache, so a cache driver is required while this is enabled.
    |
    */
    'throttle' => [
        'enabled' => true,
        'max_attempts' => 5,
        'decay_seconds' => 60,
        'lockout_seconds' => 60,
        'max_lockout_seconds' => 3600,
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Reset
    |--------------------------------------------------------------------------
    |
    | PasswordResetBroker looks users up in 'provider'. A reset token is
    | valid for expire_seconds after it is issued, and one user can request
    | at most one reset link every throttle_seconds. Both must be 1 or more.
    |
    */
    'password_reset' => [
        'provider' => 'users',
        'expire_seconds' => 3600,
        'throttle_seconds' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Email Verification
    |--------------------------------------------------------------------------
    |
    | EmailVerifier signs links to the route named 'verify_route' (a route
    | name, not a path); each link expires after expire_seconds, and one user
    | gets at most one link every throttle_seconds. Both must be 1 or more.
    | EnsureEmailVerifiedMiddleware redirects an unverified browser to
    | 'notice_route' (a URL path your app serves) and gives a JSON request
    | a 403.
    |
    */
    'verification' => [
        'verify_route' => 'verification.verify',
        'notice_route' => '/email/verify',
        'expire_seconds' => 3600,
        'throttle_seconds' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation
    |--------------------------------------------------------------------------
    |
    | RequirePasswordConfirmationMiddleware lets a request through when the
    | user confirmed their password within timeout_seconds. Otherwise a
    | browser is redirected to 'route' (a URL path your app serves) and a
    | JSON request gets a 423. One user may make max_attempts confirmation
    | attempts within decay_seconds; a correct password resets the count.
    | All numbers must be 1 or more.
    |
    */
    'password_confirmation' => [
        'timeout_seconds' => 10800, // 3 hours
        'route' => '/confirm-password',
        'throttle' => [
            'max_attempts' => 5,
            'decay_seconds' => 60,
        ],
    ],
];
