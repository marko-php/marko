<?php

declare(strict_types=1);

use Marko\Authentication\Exceptions\TooManyLoginAttemptsException;
use Marko\Authentication\Guard\SessionGuard;
use Marko\Authentication\Http\CurrentRequest;
use Marko\Authentication\Throttle\LoginThrottle;
use Marko\Cache\CacheOperations;
use Marko\Cache\Config\CacheConfig;
use Marko\Cache\Memory\Driver\ArrayCacheDriver;
use Marko\Core\Path\ProjectPaths;
use Marko\Routing\Http\Request;
use Marko\Testing\Fake\FakeAuthenticatable;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeSession;
use Marko\Testing\Fake\FakeUserProvider;

const USER_THROTTLE_SPELLINGS = [
    'admin@example.com',
    'ádmin@example.com',
    'àdmin@example.com',
    'âdmin@example.com',
];

function createThrottleCache(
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
 * A guard over a real LoginThrottle (3 attempts) and a provider that resolves
 * every spelling to the same user, as an accent-insensitive collation does.
 *
 * @return array{guard: SessionGuard, passwordChecks: stdClass}
 */
function createUserThrottledGuard(
    string $clientIp = '203.0.113.7',
    ?ArrayCacheDriver $cache = null,
    bool $userExists = true,
): array {
    $clock = new FakeClock('2026-01-01 12:00:00 UTC');
    $currentRequest = new CurrentRequest();
    $currentRequest->set(new Request(server: ['REMOTE_ADDR' => $clientIp]));
    $throttle = new LoginThrottle(
        cache: $cache ?? createThrottleCache($clock),
        clock: $clock,
        currentRequest: $currentRequest,
        maxAttempts: 3,
    );
    $passwordChecks = new stdClass();
    $passwordChecks->count = 0;
    $session = new FakeSession();
    $session->start();

    return [
        'guard' => new SessionGuard(
            session: $session,
            provider: new FakeUserProvider(
                $userExists ? [42 => new FakeAuthenticatable(id: 42)] : [],
                function ($user, array $credentials) use ($passwordChecks): bool {
                    $passwordChecks->count++;

                    return $credentials['password'] === 'secret';
                },
            ),
            name: 'web',
            loginThrottle: $throttle,
        ),
        'passwordChecks' => $passwordChecks,
    ];
}

describe('SessionGuard user-keyed login throttling', function (): void {
    it('locks out login for a user after failures with different spellings of the identifier', function (): void {
        ['guard' => $guard] = createUserThrottledGuard();

        foreach (array_slice(USER_THROTTLE_SPELLINGS, 0, 3) as $email) {
            $guard->attempt(['email' => $email, 'password' => 'wrong']);
        }

        expect(fn () => $guard->attempt(['email' => USER_THROTTLE_SPELLINGS[3], 'password' => 'wrong']))
            ->toThrow(TooManyLoginAttemptsException::class);
    });

    it('does not check the password while the resolved user is locked out', function (): void {
        ['guard' => $guard, 'passwordChecks' => $passwordChecks] = createUserThrottledGuard();

        foreach (array_slice(USER_THROTTLE_SPELLINGS, 0, 3) as $email) {
            $guard->attempt(['email' => $email, 'password' => 'wrong']);
        }

        expect(fn () => $guard->attempt(['email' => USER_THROTTLE_SPELLINGS[3], 'password' => 'secret']))
            ->toThrow(TooManyLoginAttemptsException::class)
            ->and($passwordChecks->count)->toBe(3)
            ->and($guard->check())->toBeFalse();
    });

    it('clears the user counter after a successful login', function (): void {
        ['guard' => $guard] = createUserThrottledGuard();

        $guard->attempt(['email' => USER_THROTTLE_SPELLINGS[0], 'password' => 'wrong']);
        $guard->attempt(['email' => USER_THROTTLE_SPELLINGS[1], 'password' => 'wrong']);
        $loggedIn = $guard->attempt(['email' => USER_THROTTLE_SPELLINGS[2], 'password' => 'secret']);
        $guard->attempt(['email' => USER_THROTTLE_SPELLINGS[0], 'password' => 'wrong']);
        $guard->attempt(['email' => USER_THROTTLE_SPELLINGS[1], 'password' => 'wrong']);

        expect($loggedIn)->toBeTrue()
            ->and($guard->attempt(['email' => USER_THROTTLE_SPELLINGS[3], 'password' => 'secret']))->toBeTrue();
    });

    it('still throttles repeated failures for an unknown identifier', function (): void {
        ['guard' => $guard] = createUserThrottledGuard(userExists: false);

        for ($i = 0; $i < 3; $i++) {
            $guard->attempt(['email' => 'nobody@example.com', 'password' => 'wrong']);
        }

        expect(fn () => $guard->attempt(['email' => 'NOBODY@example.com ', 'password' => 'wrong']))
            ->toThrow(TooManyLoginAttemptsException::class);
    });

    it('keeps counters separate for different clients', function (): void {
        $cache = createThrottleCache(new FakeClock('2026-01-01 12:00:00 UTC'));
        ['guard' => $attackerGuard] = createUserThrottledGuard('203.0.113.7', $cache);
        ['guard' => $ownerGuard] = createUserThrottledGuard('198.51.100.9', $cache);

        foreach (array_slice(USER_THROTTLE_SPELLINGS, 0, 3) as $email) {
            $attackerGuard->attempt(['email' => $email, 'password' => 'wrong']);
        }

        expect(fn () => $attackerGuard->attempt(['email' => USER_THROTTLE_SPELLINGS[3], 'password' => 'secret']))
            ->toThrow(TooManyLoginAttemptsException::class)
            ->and($ownerGuard->attempt(['email' => USER_THROTTLE_SPELLINGS[0], 'password' => 'secret']))->toBeTrue();
    });

    it('returns the same throttled outcome for a locked user and a locked unknown identifier', function (): void {
        ['guard' => $knownGuard] = createUserThrottledGuard();
        ['guard' => $unknownGuard] = createUserThrottledGuard(userExists: false);

        for ($i = 0; $i < 3; $i++) {
            $knownGuard->attempt(['email' => USER_THROTTLE_SPELLINGS[0], 'password' => 'wrong']);
            $unknownGuard->attempt(['email' => USER_THROTTLE_SPELLINGS[0], 'password' => 'wrong']);
        }

        $outcomes = [];

        foreach ([$knownGuard, $unknownGuard] as $guard) {
            try {
                $guard->attempt(['email' => USER_THROTTLE_SPELLINGS[0], 'password' => 'wrong']);
            } catch (TooManyLoginAttemptsException $exception) {
                $outcomes[] = [
                    $exception::class,
                    $exception->getStatusCode(),
                    $exception->getRetryAfter(),
                    $exception->getMessage(),
                ];
            }
        }

        expect($outcomes)->toHaveCount(2)
            ->and($outcomes[0])->toBe($outcomes[1]);
    });
});
