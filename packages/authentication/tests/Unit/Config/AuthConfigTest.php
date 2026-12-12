<?php

declare(strict_types=1);

use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Testing\Fake\FakeConfigRepository;
use Time\Duration;

/**
 * An AuthConfig holding the values the package config file ships for the given keys.
 *
 * @param string ...$keys dot-notation keys below "authentication"
 */
function shippedAuthConfig(
    string ...$keys,
): AuthConfig {
    $defaults = require dirname(__DIR__, 3) . '/config/authentication.php';
    $config = [];

    foreach ($keys as $key) {
        $config["authentication.$key"] = array_reduce(
            explode('.', $key),
            fn (mixed $value, string $segment): mixed => $value[$segment],
            $defaults,
        );
    }

    return new AuthConfig(new FakeConfigRepository($config));
}

describe('password reset', function (): void {
    it('loads the password reset provider', function (): void {
        $config = new AuthConfig(new FakeConfigRepository([
            'authentication.password_reset.provider' => 'customers',
        ]));

        expect($config->passwordResetProvider())->toBe('customers');
    });

    it('returns the password reset expiry and throttle from config as Durations', function (): void {
        $config = new AuthConfig(new FakeConfigRepository([
            'authentication.password_reset.expire_seconds' => 900,
            'authentication.password_reset.throttle_seconds' => 30,
        ]));

        expect($config->passwordResetExpire())->toEqual(Duration::fromSeconds(900))
            ->and($config->passwordResetThrottle())->toEqual(Duration::fromSeconds(30));
    });

    it('ships a password reset expiry of 3600 seconds and throttle of 60 seconds', function (): void {
        $config = shippedAuthConfig('password_reset.expire_seconds', 'password_reset.throttle_seconds');

        expect(Durations::toSeconds($config->passwordResetExpire()))->toBe(3600)
            ->and(Durations::toSeconds($config->passwordResetThrottle()))->toBe(60);
    });

    it('rejects a password reset expiry or throttle below one second', function (string $key, string $method): void {
        $config = new AuthConfig(new FakeConfigRepository([
            "authentication.password_reset.$key" => 0,
        ]));

        expect(fn () => $config->$method())
            ->toThrow(AuthException::class, "authentication.password_reset.$key must be a positive integer, got 0");
    })->with([
        ['expire_seconds', 'passwordResetExpire'],
        ['throttle_seconds', 'passwordResetThrottle'],
    ]);

    it('ships password reset defaults in the package config file', function (): void {
        $defaults = require dirname(__DIR__, 3) . '/config/authentication.php';

        expect($defaults['password_reset'])->toBe([
            'provider' => 'users',
            'expire_seconds' => 3600,
            'throttle_seconds' => 60,
        ]);
    });
});

describe('redirects', function (): void {
    it('reads the login and home redirects', function (): void {
        $config = new AuthConfig(new FakeConfigRepository([
            'authentication.redirects.login' => '/sign-in',
            'authentication.redirects.home' => '/account',
        ]));

        expect($config->loginRedirect())->toBe('/sign-in')
            ->and($config->homeRedirect())->toBe('/account');
    });
});

describe('password confirmation', function (): void {
    it('loads the password confirmation route and maximum attempts', function (): void {
        $config = new AuthConfig(new FakeConfigRepository([
            'authentication.password_confirmation.route' => '/user/confirm-password',
            'authentication.password_confirmation.throttle.max_attempts' => 3,
        ]));

        expect($config->passwordConfirmationRoute())->toBe('/user/confirm-password')
            ->and($config->passwordConfirmationThrottleMaxAttempts())->toBe(3);
    });

    it('returns the password confirmation timeout and throttle decay from config as Durations', function (): void {
        $config = new AuthConfig(new FakeConfigRepository([
            'authentication.password_confirmation.timeout_seconds' => 900,
            'authentication.password_confirmation.throttle.decay_seconds' => 120,
        ]));

        expect($config->passwordConfirmationTimeout())->toEqual(Duration::fromSeconds(900))
            ->and($config->passwordConfirmationThrottleDecay())->toEqual(Duration::fromSeconds(120));
    });

    it('ships a password confirmation timeout of 10800 seconds and throttle decay of 60 seconds', function (): void {
        $config = shippedAuthConfig(
            'password_confirmation.timeout_seconds',
            'password_confirmation.throttle.decay_seconds',
        );

        expect(Durations::toSeconds($config->passwordConfirmationTimeout()))->toBe(10800)
            ->and(Durations::toSeconds($config->passwordConfirmationThrottleDecay()))->toBe(60);
    });

    it('rejects a password confirmation number below one', function (string $key, string $method): void {
        $config = new AuthConfig(new FakeConfigRepository([
            "authentication.password_confirmation.$key" => 0,
        ]));

        expect(fn () => $config->$method())
            ->toThrow(
                AuthException::class,
                "authentication.password_confirmation.$key must be a positive integer, got 0",
            );
    })->with([
        ['timeout_seconds', 'passwordConfirmationTimeout'],
        ['throttle.max_attempts', 'passwordConfirmationThrottleMaxAttempts'],
        ['throttle.decay_seconds', 'passwordConfirmationThrottleDecay'],
    ]);

    it('ships password confirmation defaults in the package config file', function (): void {
        $defaults = require dirname(__DIR__, 3) . '/config/authentication.php';

        expect($defaults['password_confirmation'])->toBe([
            'timeout_seconds' => 10800,
            'route' => '/confirm-password',
            'throttle' => [
                'max_attempts' => 5,
                'decay_seconds' => 60,
            ],
        ]);
    });
});

describe('email verification', function (): void {
    it('loads the verification routes', function (): void {
        $config = new AuthConfig(new FakeConfigRepository([
            'authentication.verification.verify_route' => 'account.verify',
            'authentication.verification.notice_route' => '/account/verify',
        ]));

        expect($config->verificationVerifyRoute())->toBe('account.verify')
            ->and($config->verificationNoticeRoute())->toBe('/account/verify');
    });

    it('returns the verification expiry and throttle from config as Durations', function (): void {
        $config = new AuthConfig(new FakeConfigRepository([
            'authentication.verification.expire_seconds' => 900,
            'authentication.verification.throttle_seconds' => 30,
        ]));

        expect($config->verificationExpire())->toEqual(Duration::fromSeconds(900))
            ->and($config->verificationThrottle())->toEqual(Duration::fromSeconds(30));
    });

    it('ships a verification expiry of 3600 seconds and throttle of 60 seconds', function (): void {
        $config = shippedAuthConfig('verification.expire_seconds', 'verification.throttle_seconds');

        expect(Durations::toSeconds($config->verificationExpire()))->toBe(3600)
            ->and(Durations::toSeconds($config->verificationThrottle()))->toBe(60);
    });

    it('rejects a verification expiry or throttle below one second', function (string $key, string $method): void {
        $config = new AuthConfig(new FakeConfigRepository([
            "authentication.verification.$key" => 0,
        ]));

        expect(fn () => $config->$method())
            ->toThrow(AuthException::class, "authentication.verification.$key must be a positive integer, got 0");
    })->with([
        ['expire_seconds', 'verificationExpire'],
        ['throttle_seconds', 'verificationThrottle'],
    ]);

    it('ships email verification defaults in the package config file', function (): void {
        $defaults = require dirname(__DIR__, 3) . '/config/authentication.php';

        expect($defaults['verification'])->toBe([
            'verify_route' => 'verification.verify',
            'notice_route' => '/email/verify',
            'expire_seconds' => 3600,
            'throttle_seconds' => 60,
        ]);
    });
});

it('creates AuthConfig class', function () {
    $config = new AuthConfig(new FakeConfigRepository());

    expect($config)->toBeInstanceOf(AuthConfig::class);
});

it('loads default guard name', function () {
    $config = new AuthConfig(new FakeConfigRepository([
        'authentication.default.guard' => 'session',
    ]));

    expect($config->defaultGuard())->toBe('session');
});

it('loads default provider name', function () {
    $config = new AuthConfig(new FakeConfigRepository([
        'authentication.default.provider' => 'users',
    ]));

    expect($config->defaultProvider())->toBe('users');
});

it('loads guards configuration array', function () {
    $guardsConfig = [
        'session' => ['driver' => 'session', 'provider' => 'users'],
        'token' => ['driver' => 'token', 'provider' => 'users'],
    ];
    $config = new AuthConfig(new FakeConfigRepository([
        'authentication.guards' => $guardsConfig,
    ]));

    expect($config->guards())->toBe($guardsConfig);
});

it('loads providers configuration array', function () {
    $providersConfig = [
        'users' => ['driver' => 'eloquent', 'model' => 'App\\User'],
        'admins' => ['driver' => 'database', 'table' => 'admins'],
    ];
    $config = new AuthConfig(new FakeConfigRepository([
        'authentication.providers' => $providersConfig,
    ]));

    expect($config->providers())->toBe($providersConfig);
});

it('loads password hasher settings', function () {
    $passwordConfig = [
        'driver' => 'bcrypt',
        'bcrypt' => ['cost' => 12],
    ];
    $config = new AuthConfig(new FakeConfigRepository([
        'authentication.password' => $passwordConfig,
    ]));

    expect($config->passwordConfig())->toBe($passwordConfig);
});

it('loads remember token settings', function () {
    $rememberConfig = [
        'lifetime' => 43200,
        'cookie' => ['prefix' => 'remember_'],
    ];
    $config = new AuthConfig(new FakeConfigRepository([
        'authentication.remember' => $rememberConfig,
    ]));

    expect($config->rememberConfig())->toBe($rememberConfig);
});

it('provides getter for bcrypt cost', function () {
    $config = new AuthConfig(new FakeConfigRepository([
        'authentication.password.bcrypt.cost' => 14,
    ]));

    expect($config->bcryptCost())->toBe(14);
});

it('reads default guard from config without fallback', function () {
    $config = new AuthConfig(new FakeConfigRepository([
        'authentication.default.guard' => 'token',
    ]));

    expect($config->defaultGuard())->toBe('token');
});

it('reads default provider from config without fallback', function () {
    $config = new AuthConfig(new FakeConfigRepository([
        'authentication.default.provider' => 'admins',
    ]));

    expect($config->defaultProvider())->toBe('admins');
});

it('reads bcrypt cost from config without fallback', function () {
    $config = new AuthConfig(new FakeConfigRepository([
        'authentication.password.bcrypt.cost' => 10,
    ]));

    expect($config->bcryptCost())->toBe(10);
});

it('config file contains all required keys with defaults', function () {
    $configPath = dirname(__DIR__, 3) . '/config/authentication.php';
    $config = require $configPath;

    expect(file_exists($configPath))->toBeTrue()
        ->and($config)->toBeArray()
        ->and($config)->toHaveKey('default')
        ->and($config['default'])->toHaveKey('guard')
        ->and($config['default'])->toHaveKey('provider')
        ->and($config)->toHaveKey('password')
        ->and($config['password'])->toHaveKey('bcrypt')
        ->and($config['password']['bcrypt'])->toHaveKey('cost');
});

it('has no password.driver key in the shipped authentication config', function () {
    $config = require dirname(__DIR__, 3) . '/config/authentication.php';

    expect($config['password'])->not->toHaveKey('driver')
        ->and($config['password']['bcrypt']['cost'])->toBe(12);
});

describe('login throttle', function (): void {
    it('returns the three throttle windows from config as Durations', function (): void {
        $config = new AuthConfig(new FakeConfigRepository([
            'authentication.throttle.decay_seconds' => 90,
            'authentication.throttle.lockout_seconds' => 45,
            'authentication.throttle.max_lockout_seconds' => 7200,
        ]));

        expect($config->throttleDecay())->toEqual(Duration::fromSeconds(90))
            ->and($config->throttleLockout())->toEqual(Duration::fromSeconds(45))
            ->and($config->throttleMaxLockout())->toEqual(Duration::fromSeconds(7200));
    });

    it('ships throttle windows of 60, 60 and 3600 seconds in the package config file', function (): void {
        $config = shippedAuthConfig(
            'throttle.decay_seconds',
            'throttle.lockout_seconds',
            'throttle.max_lockout_seconds',
        );

        expect(Durations::toSeconds($config->throttleDecay()))->toBe(60)
            ->and(Durations::toSeconds($config->throttleLockout()))->toBe(60)
            ->and(Durations::toSeconds($config->throttleMaxLockout()))->toBe(3600);
    });

    it('rejects a negative throttle window naming the config key', function (string $key, string $method): void {
        $config = new AuthConfig(new FakeConfigRepository([
            "authentication.throttle.$key" => -5,
        ]));

        expect(fn () => $config->$method())
            ->toThrow(InvalidDurationException::class, "authentication.throttle.$key");
    })->with([
        ['decay_seconds', 'throttleDecay'],
        ['lockout_seconds', 'throttleLockout'],
        ['max_lockout_seconds', 'throttleMaxLockout'],
    ]);
});

describe('remember cookie', function (): void {
    it('returns authentication.remember.lifetime minutes as a Duration', function (): void {
        $config = new AuthConfig(new FakeConfigRepository([
            'authentication.remember.lifetime' => 1440,
        ]));

        expect($config->rememberLifetime())->toEqual(Duration::fromMinutes(1440))
            ->and(Durations::toSeconds($config->rememberLifetime()))->toBe(86400);
    });

    it('ships a remember lifetime of 30 days in the package config file', function (): void {
        $config = shippedAuthConfig('remember.lifetime');

        expect(Durations::toSeconds($config->rememberLifetime()))->toBe(2_592_000);
    });

    it('returns remember cookie prefix from config', function (): void {
        $config = new AuthConfig(new FakeConfigRepository([
            'authentication.remember.cookie.prefix' => 'keep_',
        ]));

        expect($config->rememberCookiePrefix())->toBe('keep_');
    });

    it('returns remember cookie path, domain, http only and same site from config', function (): void {
        $config = new AuthConfig(new FakeConfigRepository([
            'authentication.remember.cookie.path' => '/app',
            'authentication.remember.cookie.domain' => 'example.com',
            'authentication.remember.cookie.http_only' => false,
            'authentication.remember.cookie.same_site' => 'Strict',
        ]));

        expect($config->rememberCookiePath())->toBe('/app')
            ->and($config->rememberCookieDomain())->toBe('example.com')
            ->and($config->rememberCookieHttpOnly())->toBeFalse()
            ->and($config->rememberCookieSameSite())->toBe('Strict');
    });

    it('returns null remember cookie domain when configured as empty string', function (): void {
        $config = new AuthConfig(new FakeConfigRepository([
            'authentication.remember.cookie.domain' => '',
        ]));

        expect($config->rememberCookieDomain())->toBeNull();
    });

    it('follows session cookie secure flag when remember cookie secure is null', function (): void {
        $config = new AuthConfig(new FakeConfigRepository([
            'authentication.remember.cookie.secure' => null,
            'session.cookie.secure' => false,
        ]));

        expect($config->rememberCookieSecure())->toBeFalse();
    });

    it('uses explicit remember cookie secure flag when configured', function (): void {
        $config = new AuthConfig(new FakeConfigRepository([
            'authentication.remember.cookie.secure' => true,
            'session.cookie.secure' => false,
        ]));

        expect($config->rememberCookieSecure())->toBeTrue();
    });

    it('ships remember defaults in the package config file', function (): void {
        $defaults = require dirname(__DIR__, 3) . '/config/authentication.php';

        expect($defaults['remember'])->toBe([
            'lifetime' => 43200,
            'cookie' => [
                'prefix' => 'remember_',
                'path' => '/',
                'domain' => '',
                'secure' => null,
                'http_only' => true,
                'same_site' => 'Lax',
            ],
        ]);
    });
});

describe('guardConfig', function (): void {
    it('returns one guard entry', function (): void {
        $config = new AuthConfig(new FakeConfigRepository([
            'authentication.guards' => ['admin' => ['driver' => 'session', 'provider' => 'admins']],
        ]));

        expect($config->guardConfig('admin'))->toBe(['driver' => 'session', 'provider' => 'admins']);
    });

    it('throws for an undefined guard', function (): void {
        $config = new AuthConfig(new FakeConfigRepository([
            'authentication.guards' => ['web' => ['driver' => 'session']],
        ]));

        $config->guardConfig('admin');
    })->throws(AuthException::class, "Guard 'admin' is not defined in authentication.guards");
});
