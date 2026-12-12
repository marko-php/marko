<?php

declare(strict_types=1);

use Marko\Authentication\Contracts\LoginThrottleInterface;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Authentication\Exceptions\TooManyLoginAttemptsException;
use Marko\Authentication\Http\CurrentRequest;
use Marko\Authentication\Throttle\LoginThrottle;
use Marko\Authentication\Throttle\NullLoginThrottle;
use Marko\Cache\CacheOperations;
use Marko\Cache\Config\CacheConfig;
use Marko\Cache\Memory\Driver\ArrayCacheDriver;
use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Core\Path\ProjectPaths;
use Marko\Core\Time\Durations;
use Marko\RateLimiter\ClientIpKeyResolver;
use Marko\RateLimiter\ClientIpResolver;
use Marko\RateLimiter\Config\RateLimiterConfig;
use Marko\RateLimiter\Contracts\RateLimitKeyResolverInterface;
use Marko\Routing\Http\ForwardedOrigin;
use Marko\Routing\Http\Request;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Time\Duration;

const THROTTLE_CREDENTIALS = ['email' => 'admin@example.com', 'password' => 'guess'];

/**
 * @param array<string, mixed> $overrides
 */
function createLoginThrottle(
    FakeClock $clock,
    ?CurrentRequest $currentRequest = null,
    array $overrides = [],
): LoginThrottle {
    return new LoginThrottle(...[
        'cache' => createLoginThrottleCache($clock),
        'clock' => $clock,
        'currentRequest' => $currentRequest ?? currentRequestFrom('203.0.113.7'),
        'maxAttempts' => 3,
        'decay' => Duration::fromSeconds(60),
        'lockout' => Duration::fromSeconds(30),
        'maxLockout' => Duration::fromSeconds(100),
        ...$overrides,
    ]);
}

/**
 * A LoginThrottle with the constructor's default limits.
 */
function createDefaultLoginThrottle(
    FakeClock $clock,
): LoginThrottle {
    return new LoginThrottle(
        cache: createLoginThrottleCache($clock),
        clock: $clock,
        currentRequest: currentRequestFrom('203.0.113.7'),
    );
}

function createLoginThrottleCache(
    FakeClock $clock,
): ArrayCacheDriver {
    return new ArrayCacheDriver(new CacheConfig(
        new FakeConfigRepository([
            'cache.path' => sys_get_temp_dir(),
            'cache.default_ttl' => 3600,
            'cache.driver' => 'array',
        ]),
        new ProjectPaths(),
    ), $clock, new CacheOperations());
}

/**
 * The cache key LoginThrottle keeps the lockout under for THROTTLE_CREDENTIALS from 203.0.113.7.
 */
function throttleLockoutKey(): string
{
    return 'auth_throttle.' . hash(
        'xxh128',
        implode("\0", ['web', 'email=admin%40example.com', '203.0.113.7']),
    ) . '.lockout';
}

function currentRequestFrom(
    string $ip,
): CurrentRequest {
    $currentRequest = new CurrentRequest();
    $currentRequest->set(new Request(server: ['REMOTE_ADDR' => $ip]));

    return $currentRequest;
}

/**
 * @param array<string, mixed> $credentials
 */
function failLogins(
    LoginThrottle $throttle,
    int $times,
    array $credentials = THROTTLE_CREDENTIALS,
): void {
    for ($i = 0; $i < $times; $i++) {
        $throttle->recordFailure('web', $credentials);
    }
}

/**
 * Seconds the throttle would ask the client to wait, or null when not locked out.
 *
 * @param array<string, mixed> $credentials
 */
function lockoutRetryAfter(
    LoginThrottle $throttle,
    array $credentials = THROTTLE_CREDENTIALS,
): ?int {
    try {
        $throttle->ensureNotLockedOut('web', $credentials);
    } catch (TooManyLoginAttemptsException $exception) {
        return Durations::toSeconds($exception->getRetryAfter());
    }

    return null;
}

describe('LoginThrottle', function (): void {
    beforeEach(function (): void {
        $this->clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $this->throttle = createLoginThrottle($this->clock);
    });

    it('implements LoginThrottleInterface', function (): void {
        expect($this->throttle)->toBeInstanceOf(LoginThrottleInterface::class);
    });

    it('allows attempts below the failure limit', function (): void {
        failLogins($this->throttle, 2);

        expect(lockoutRetryAfter($this->throttle))->toBeNull();
    });

    it('locks out after max_attempts failures for lockout_seconds', function (): void {
        failLogins($this->throttle, 3);

        expect(lockoutRetryAfter($this->throttle))->toBe(30);
    });

    it('lets the client try again once the lockout ends', function (): void {
        failLogins($this->throttle, 3);
        $this->clock->travel('+31 seconds');

        expect(lockoutRetryAfter($this->throttle))->toBeNull();
    });

    it('forgets failures older than decay_seconds', function (): void {
        failLogins($this->throttle, 2);
        $this->clock->travel('+61 seconds');
        failLogins($this->throttle, 2);

        expect(lockoutRetryAfter($this->throttle))->toBeNull();
    });

    it('doubles each further lockout, capped at max_lockout_seconds', function (): void {
        $durations = [];

        for ($lockout = 0; $lockout < 4; $lockout++) {
            failLogins($this->throttle, 3);
            $durations[] = lockoutRetryAfter($this->throttle);
            $this->clock->travel('+' . $durations[$lockout] . ' seconds');
        }

        expect($durations)->toBe([30, 60, 100, 100]);
    });

    it('clears failures and lockout history on clear()', function (): void {
        failLogins($this->throttle, 3);
        $this->throttle->clear('web', THROTTLE_CREDENTIALS);
        failLogins($this->throttle, 2);

        expect(lockoutRetryAfter($this->throttle))->toBeNull();

        failLogins($this->throttle, 1);

        expect(lockoutRetryAfter($this->throttle))->toBe(30);
    });

    it('normalises the login identifier by case and surrounding whitespace', function (): void {
        failLogins($this->throttle, 3, ['email' => '  Admin@Example.COM ', 'password' => 'a']);

        expect(lockoutRetryAfter($this->throttle, ['email' => 'admin@example.com', 'password' => 'b']))->toBe(30);
    });

    it('keys the lockout on the identifier, not the guessed password', function (): void {
        failLogins($this->throttle, 3);

        expect(lockoutRetryAfter($this->throttle, ['email' => 'other@example.com', 'password' => 'guess']))
            ->toBeNull();
    });

    it('locks an identifier out only for the client that failed', function (): void {
        $currentRequest = currentRequestFrom('203.0.113.7');
        $throttle = createLoginThrottle($this->clock, $currentRequest);
        failLogins($throttle, 3);

        $currentRequest->set(new Request(server: ['REMOTE_ADDR' => '198.51.100.9']));

        expect(lockoutRetryAfter($throttle))->toBeNull();
    });

    it('keys the client by the rate limiter key resolver when one is given', function (): void {
        $currentRequest = currentRequestFrom('2001:db8::1');
        $resolver = new class () implements RateLimitKeyResolverInterface
        {
            public function resolve(
                Request $request,
            ): string {
                return '2001:db8::/64';
            }
        };
        $throttle = createLoginThrottle($this->clock, $currentRequest, ['rateLimitKeyResolver' => $resolver]);
        failLogins($throttle, 3);

        // Another address in the same /64 shares the lockout
        $currentRequest->set(new Request(server: ['REMOTE_ADDR' => '2001:db8::ffff']));

        expect(lockoutRetryAfter($throttle))->toBe(30);
    });

    it(
        'throttles logins by the visitor\'s address behind a trusted proxy',
        function (bool $withKeyResolver): void {
            $overrides = $withKeyResolver
                ? ['rateLimitKeyResolver' => new ClientIpKeyResolver(
                    new ClientIpResolver(),
                    new RateLimiterConfig(new FakeConfigRepository(['ratelimiter.ipv6_prefix' => 64])),
                )]
                : [];
            $viaProxy = fn (string $visitor): Request => new Request(server: ['REMOTE_ADDR' => '10.0.0.1'])
                ->withForwardedOrigin(new ForwardedOrigin(ip: $visitor));
            $currentRequest = new CurrentRequest();
            $currentRequest->set($viaProxy('203.0.113.7'));
            $throttle = createLoginThrottle($this->clock, $currentRequest, $overrides);
            failLogins($throttle, 3);

            $currentRequest->set($viaProxy('198.51.100.9'));
            $otherVisitorRetryAfter = lockoutRetryAfter($throttle);

            $currentRequest->set($viaProxy('203.0.113.7'));

            expect($otherVisitorRetryAfter)->toBeNull()
                ->and(lockoutRetryAfter($throttle))->toBe(30);
        },
    )->with([
        'without a key resolver' => [false],
        'with a key resolver' => [true],
    ]);

    it('throttles by identifier alone outside an HTTP request', function (): void {
        $throttle = createLoginThrottle($this->clock, new CurrentRequest());
        failLogins($throttle, 3);

        expect(lockoutRetryAfter($throttle))->toBe(30);
    });

    it('throws a helpful error when enabled without a cache driver', function (): void {
        $throttle = new LoginThrottle(cache: null, clock: $this->clock, currentRequest: new CurrentRequest());

        expect(fn () => $throttle->ensureNotLockedOut('web', THROTTLE_CREDENTIALS))
            ->toThrow(AuthException::class, 'no cache driver is installed');
    });

    it('rejects a non-positive limit', function (string $parameter, string $configKey): void {
        expect(fn () => createLoginThrottle($this->clock, overrides: [$parameter => 0]))
            ->toThrow(AuthException::class, "authentication.throttle.$configKey must be a positive integer, got 0");
    })->with([
        ['maxAttempts', 'max_attempts'],
    ]);

    it('rejects a zero or negative throttle Duration', function (string $parameter, string $configKey): void {
        expect(fn () => createLoginThrottle($this->clock, overrides: [$parameter => Duration::fromSeconds(0)]))
            ->toThrow(
                AuthException::class,
                "authentication.throttle.$configKey must be a positive integer, got 0 seconds",
            )
            ->and(fn () => createLoginThrottle($this->clock, overrides: [
                $parameter => Duration::fromSeconds(5)->negate(),
            ]))
            ->toThrow(
                AuthException::class,
                "authentication.throttle.$configKey must be a positive integer, got -5 seconds",
            );
    })->with([
        ['decay', 'decay_seconds'],
        ['lockout', 'lockout_seconds'],
        ['maxLockout', 'max_lockout_seconds'],
    ]);

    it('locks a client out for the lockout Duration after too many failures', function (): void {
        failLogins($this->throttle, 3);
        $this->clock->travel('+29 seconds');

        expect(lockoutRetryAfter($this->throttle))->toBe(1);

        $this->clock->travel('+1 second');

        expect(lockoutRetryAfter($this->throttle))->toBeNull();
    });

    it('locks out for 60 seconds with the default lockout Duration', function (): void {
        $throttle = createDefaultLoginThrottle($this->clock);
        failLogins($throttle, 5);

        expect(lockoutRetryAfter($throttle))->toBe(60);
    });

    it('doubles the lockout Duration on each repeat lockout up to the maximum', function (): void {
        $throttle = createDefaultLoginThrottle($this->clock);
        $durations = [];

        for ($lockout = 0; $lockout < 8; $lockout++) {
            failLogins($throttle, 5);
            $durations[] = lockoutRetryAfter($throttle);
        }

        expect($durations)->toBe([60, 120, 240, 480, 960, 1920, 3600, 3600]);
    });

    it('remembers lockouts for twice the maximum lockout', function (): void {
        $throttle = createDefaultLoginThrottle($this->clock);
        failLogins($throttle, 5);
        $this->clock->travel('+7199 seconds');
        failLogins($throttle, 5);

        expect(lockoutRetryAfter($throttle))->toBe(120);

        $this->clock->travel('+121 seconds');
        $this->clock->travel('+7200 seconds');
        failLogins($throttle, 5);

        expect(lockoutRetryAfter($throttle))->toBe(60);
    });

    it('forgets failures once the decay Duration has passed', function (): void {
        $throttle = createDefaultLoginThrottle($this->clock);
        failLogins($throttle, 4);
        $this->clock->travel('+59 seconds');
        failLogins($throttle, 1);

        expect(lockoutRetryAfter($throttle))->toBe(60);

        $throttle->clear('web', THROTTLE_CREDENTIALS);
        failLogins($throttle, 4);
        $this->clock->travel('+61 seconds');
        failLogins($throttle, 1);

        expect(lockoutRetryAfter($throttle))->toBeNull();
    });

    it('reports the time left in a lockout as a Duration', function (): void {
        failLogins($this->throttle, 3);
        $this->clock->travel('+10 seconds');

        try {
            $this->throttle->ensureNotLockedOut('web', THROTTLE_CREDENTIALS);
            $retryAfter = null;
        } catch (TooManyLoginAttemptsException $exception) {
            $retryAfter = $exception->getRetryAfter();
        }

        expect($retryAfter)->toEqual(Duration::fromSeconds(20));
    });

    it('honours a lockout stored as an integer timestamp before the upgrade', function (): void {
        $cache = createLoginThrottleCache($this->clock);
        $cache->set(throttleLockoutKey(), $this->clock->now()->getTimestamp() + 45, Duration::fromSeconds(45));
        $throttle = createLoginThrottle($this->clock, overrides: ['cache' => $cache]);

        expect(lockoutRetryAfter($throttle))->toBe(45);
    });

    it('lets the client proceed when the stored lockout ended now or in the past', function (int $offset): void {
        $cache = createLoginThrottleCache($this->clock);
        $cache->set(throttleLockoutKey(), $this->clock->now()->getTimestamp() + $offset, Duration::fromSeconds(60));
        $throttle = createLoginThrottle($this->clock, overrides: ['cache' => $cache]);

        expect(lockoutRetryAfter($throttle))->toBeNull();
    })->with([
        'exactly now' => [0],
        'one second ago' => [-1],
    ]);
});

describe('NullLoginThrottle', function (): void {
    it('never locks anyone out', function (): void {
        $throttle = new NullLoginThrottle();

        for ($i = 0; $i < 10; $i++) {
            $throttle->recordFailure('web', THROTTLE_CREDENTIALS);
        }

        $throttle->ensureNotLockedOut('web', THROTTLE_CREDENTIALS);
        $throttle->clear('web', THROTTLE_CREDENTIALS);

        expect($throttle)->toBeInstanceOf(LoginThrottleInterface::class);
    });
});

describe('TooManyLoginAttemptsException', function (): void {
    it('renders as 429 Too Many Requests with Retry-After', function (): void {
        $exception = TooManyLoginAttemptsException::lockedOut('web', Duration::fromSeconds(42));

        expect($exception)->toBeInstanceOf(HttpExceptionInterface::class)
            ->and($exception)->toBeInstanceOf(AuthException::class)
            ->and($exception->getStatusCode())->toBe(429)
            ->and($exception->getHeaders())->toBe(['Retry-After' => '42'])
            ->and($exception->getResponseData())->toBe([
                'message' => 'Too many login attempts. Please try again later.',
                'retry_after' => 42,
            ])
            ->and($exception->getContext())->toContain("guard 'web'");
    });

    it('writes Retry-After and retry_after in whole seconds, at least 1', function (
        Duration $retryAfter,
        int $seconds,
    ): void {
        $exception = TooManyLoginAttemptsException::lockedOut('web', $retryAfter);

        expect($exception->getRetryAfter())->toEqual(Duration::fromSeconds($seconds))
            ->and($exception->getHeaders())->toBe(['Retry-After' => (string) $seconds])
            ->and($exception->getResponseData()['retry_after'])->toBe($seconds)
            ->and($exception->getContext())->toContain("for $seconds more seconds");
    })->with([
        '45 seconds' => [Duration::fromSeconds(45), 45],
        '1.5 seconds rounds up' => [Duration::fromMilliseconds(1500), 2],
        'zero is one second' => [Duration::fromSeconds(0), 1],
    ]);
});
