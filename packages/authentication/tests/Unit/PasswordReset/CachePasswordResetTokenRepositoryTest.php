<?php

declare(strict_types=1);

use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Contracts\PasswordResetTokenRepositoryInterface;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Authentication\PasswordReset\CachePasswordResetTokenRepository;
use Marko\Cache\CacheOperations;
use Marko\Cache\Config\CacheConfig;
use Marko\Cache\Memory\Driver\ArrayCacheDriver;
use Marko\Core\Path\ProjectPaths;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * @return array{CachePasswordResetTokenRepository, FakeClock, ArrayCacheDriver}
 */
function cacheResetTokenRepository(): array
{
    $clock = new FakeClock('2026-06-01 12:00:00');
    $cache = new ArrayCacheDriver(new CacheConfig(
        new FakeConfigRepository([
            'cache.path' => sys_get_temp_dir(),
            'cache.default_ttl' => 3600,
            'cache.driver' => 'array',
        ]),
        new ProjectPaths(),
    ), $clock, new CacheOperations());
    $authConfig = new AuthConfig(new FakeConfigRepository([
        'authentication.password_reset.expire_seconds' => 600,
    ]));

    return [new CachePasswordResetTokenRepository($cache, $authConfig), $clock, $cache];
}

it('implements PasswordResetTokenRepositoryInterface', function (): void {
    [$repository] = cacheResetTokenRepository();

    expect($repository)->toBeInstanceOf(PasswordResetTokenRepositoryInterface::class);
});

it('stores and finds a token hash with its creation time', function (): void {
    [$repository, $clock] = cacheResetTokenRepository();

    $repository->store(7, 'hash-7', $clock->now());
    $record = $repository->find(7);

    expect($record)->not->toBeNull()
        ->and($record->tokenHash)->toBe('hash-7')
        ->and($record->createdAt->getTimestamp())->toBe($clock->now()->getTimestamp());
});

it('returns null when no token is stored for the user', function (): void {
    [$repository] = cacheResetTokenRepository();

    expect($repository->find(7))->toBeNull();
});

it('replaces an existing token for the same user', function (): void {
    [$repository, $clock] = cacheResetTokenRepository();

    $repository->store(7, 'first', $clock->now());
    $repository->store(7, 'second', $clock->now());

    expect($repository->find(7)->tokenHash)->toBe('second');
});

it('keeps tokens of different users apart, including string identifiers', function (): void {
    [$repository, $clock] = cacheResetTokenRepository();

    $repository->store(7, 'hash-7', $clock->now());
    $repository->store('user:{uuid}/8', 'hash-8', $clock->now());

    expect($repository->find(7)->tokenHash)->toBe('hash-7')
        ->and($repository->find('user:{uuid}/8')->tokenHash)->toBe('hash-8');
});

it('deletes the token for a user', function (): void {
    [$repository, $clock] = cacheResetTokenRepository();
    $repository->store(7, 'hash-7', $clock->now());

    $repository->delete(7);

    expect($repository->find(7))->toBeNull();
});

it('lets the cache drop a token once expire_seconds have passed', function (): void {
    [$repository, $clock] = cacheResetTokenRepository();
    $repository->store(7, 'hash-7', $clock->now());

    $clock->travel('+601 seconds');

    expect($repository->find(7))->toBeNull();
});

it('reports zero from deleteExpired because the cache expires tokens itself', function (): void {
    [$repository, $clock] = cacheResetTokenRepository();
    $repository->store(7, 'hash-7', $clock->now());

    expect($repository->deleteExpired($clock->now()->modify('+1 day')))->toBe(0);
});

it('throws when the cached record is not a token record', function (): void {
    [$repository, , $cache] = cacheResetTokenRepository();
    $repository->store(7, 'hash-7', new DateTimeImmutable());
    $cache->set('auth.password_reset.' . hash('sha256', '7'), 'garbage');

    expect(fn () => $repository->find(7))->toThrow(AuthException::class, 'password reset token');
});

it('consumes a matching token and returns its record', function (): void {
    [$repository, $clock] = cacheResetTokenRepository();
    $repository->store(7, 'hash-7', $clock->now());

    $record = $repository->consume(7, 'hash-7');

    expect($record)->not->toBeNull()
        ->and($record->tokenHash)->toBe('hash-7')
        ->and($repository->find(7))->toBeNull();
});

it('returns null and deletes nothing when the token hash does not match', function (): void {
    [$repository, $clock] = cacheResetTokenRepository();
    $repository->store(7, 'hash-7', $clock->now());

    $record = $repository->consume(7, 'other-hash');

    expect($record)->toBeNull()
        ->and($repository->find(7)->tokenHash)->toBe('hash-7');
});

it('returns null when the token was already consumed', function (): void {
    [$repository, $clock] = cacheResetTokenRepository();
    $repository->store(7, 'hash-7', $clock->now());
    $repository->consume(7, 'hash-7');

    expect($repository->consume(7, 'hash-7'))->toBeNull();
});

it('lets only one caller consume a token even when the entry is read again before its deletion', function (): void {
    [$repository, $clock] = cacheResetTokenRepository();
    $repository->store(7, 'hash-7', $clock->now());

    $first = $repository->consume(7, 'hash-7');
    $repository->store(7, 'hash-7', $clock->now());
    $second = $repository->consume(7, 'hash-7');

    expect($first)->not->toBeNull()
        ->and($second)->toBeNull();
});

it('stores a reset token in the cache for the reset expiry Duration', function (): void {
    [$repository, $clock] = cacheResetTokenRepository();
    $repository->store(7, 'hash-7', $clock->now());

    $clock->travel('+599 seconds');
    $stillThere = $repository->find(7) !== null;
    $clock->travel('+2 seconds');

    expect($stillThere)->toBeTrue()
        ->and($repository->find(7))->toBeNull();
});

it('keeps the cache entry shape of a token hash and an integer creation timestamp', function (): void {
    [$repository, $clock, $cache] = cacheResetTokenRepository();
    $repository->store(7, 'hash-7', $clock->now());

    expect($cache->get('auth.password_reset.' . hash('sha256', '7')))
        ->toBe(['token_hash' => 'hash-7', 'created_at' => $clock->now()->getTimestamp()]);
});

it('still finds and consumes a token cached before the upgrade, once', function (): void {
    [$repository, $clock, $cache] = cacheResetTokenRepository();
    $createdAt = $clock->now()->getTimestamp() - 100;
    $cache->set(
        'auth.password_reset.' . hash('sha256', '7'),
        ['token_hash' => 'old-hash', 'created_at' => $createdAt],
    );

    $found = $repository->find(7);
    $first = $repository->consume(7, 'old-hash');
    $cache->set(
        'auth.password_reset.' . hash('sha256', '7'),
        ['token_hash' => 'old-hash', 'created_at' => $createdAt],
    );

    expect($found->createdAt->getTimestamp())->toBe($createdAt)
        ->and($first->tokenHash)->toBe('old-hash')
        ->and($repository->consume(7, 'old-hash'))->toBeNull();
});

it('still blocks a second use when a consumed marker was written before the upgrade', function (): void {
    [$repository, $clock, $cache] = cacheResetTokenRepository();
    $repository->store(7, 'hash-7', $clock->now());
    $cache->set('auth.password_reset.consumed.hash-7', true);

    expect($repository->consume(7, 'hash-7'))->toBeNull();
});

it('keeps a consumed marker for the reset expiry Duration', function (): void {
    [$repository, $clock, $cache] = cacheResetTokenRepository();
    $repository->store(7, 'hash-7', $clock->now());
    $repository->consume(7, 'hash-7');

    $clock->travel('+599 seconds');
    $stillMarked = $cache->has('auth.password_reset.consumed.hash-7');
    $clock->travel('+2 seconds');

    expect($stillMarked)->toBeTrue()
        ->and($cache->has('auth.password_reset.consumed.hash-7'))->toBeFalse();
});
