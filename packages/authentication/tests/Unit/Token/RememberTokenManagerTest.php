<?php

declare(strict_types=1);

use Marko\Authentication\Token\RememberTokenManager;
use Marko\Core\Time\Durations;
use Marko\Testing\Fake\FakeClock;
use Time\Duration;

it('generates cryptographically secure tokens', function () {
    $manager = new RememberTokenManager(new FakeClock());

    $token = $manager->generate();

    // Token should be 64 characters (32 bytes hex encoded)
    expect($token)->toBeString()
        ->and(strlen($token))->toBe(64)
        ->and(ctype_xdigit($token))->toBeTrue();
});

it('generates unique tokens each time', function () {
    $manager = new RememberTokenManager(new FakeClock());

    $tokens = [];
    for ($i = 0; $i < 100; $i++) {
        $tokens[] = $manager->generate();
    }

    // All tokens should be unique
    expect(count(array_unique($tokens)))->toBe(100);
});

it('generates unique hex selectors with no cookie separator in them', function () {
    $manager = new RememberTokenManager(new FakeClock());

    $selectors = array_map(fn (): string => $manager->generateSelector(), range(1, 100));
    $isHex = fn (string $selector): bool => strlen($selector) === 32
        && ctype_xdigit($selector);

    expect(count(array_unique($selectors)))->toBe(100)
        ->and(array_all($selectors, $isHex))->toBeTrue();
});

it('hashes token for storage', function () {
    $manager = new RememberTokenManager(new FakeClock());

    $token = $manager->generate();
    $hash = $manager->hash($token);

    // Hash should be SHA-256 (64 hex characters)
    expect($hash)->toBeString()
        ->and(strlen($hash))->toBe(64)
        ->and(ctype_xdigit($hash))->toBeTrue()
        ->and($hash)->not->toBe($token);
});

it('validates token with timing-safe comparison', function () {
    $manager = new RememberTokenManager(new FakeClock());

    $token = $manager->generate();
    $storedHash = $manager->hash($token);

    // Valid token should validate
    expect($manager->validate($token, $storedHash))->toBeTrue();

    // Invalid token should not validate
    $wrongToken = $manager->generate();
    expect($manager->validate($wrongToken, $storedHash))->toBeFalse();
});

it('treats a token as valid until the clock passes its lifetime', function () {
    $clock = new FakeClock('2026-01-01 12:00:00 UTC');
    $manager = new RememberTokenManager($clock, lifetime: Duration::fromMinutes(60));
    $createdAt = $clock->now();

    expect($manager->isExpired($createdAt))->toBeFalse();

    $clock->travel('+30 minutes');
    expect($manager->isExpired($createdAt))->toBeFalse();

    $clock->travel('+30 minutes');
    expect($manager->isExpired($createdAt))->toBeFalse();
});

it('treats a token as expired one second after its lifetime on the clock', function () {
    $clock = new FakeClock('2026-01-01 12:00:00 UTC');
    $manager = new RememberTokenManager($clock, lifetime: Duration::fromMinutes(60));
    $createdAt = $clock->now();

    $clock->travel('+60 minutes +1 second');

    expect($manager->isExpired($createdAt))->toBeTrue();
});

it('supports configurable token lifetime', function () {
    $clock = new FakeClock('2026-01-01 12:00:00 UTC');

    // Short lifetime
    $shortManager = new RememberTokenManager($clock, lifetime: Duration::fromMinutes(5));
    expect($shortManager->isExpired($clock->now()->modify('-6 minutes')))->toBeTrue();

    // Long lifetime
    $longManager = new RememberTokenManager($clock, lifetime: Duration::fromMinutes(60 * 24 * 7)); // 7 days
    expect($longManager->isExpired($clock->now()->modify('-6 days')))->toBeFalse();

    // Default lifetime (30 days)
    $defaultManager = new RememberTokenManager($clock);
    expect($defaultManager->isExpired($clock->now()->modify('-29 days')))->toBeFalse()
        ->and($defaultManager->isExpired($clock->now()->modify('-31 days')))->toBeTrue();
});

it('filters expired tokens against the injected clock', function () {
    $clock = new FakeClock('2026-01-01 12:00:00 UTC');
    $manager = new RememberTokenManager($clock, lifetime: Duration::fromMinutes(60));
    $now = $clock->now();

    $tokens = [
        ['hash' => 'hash1', 'created_at' => $now->modify('-30 minutes')], // valid
        ['hash' => 'hash2', 'created_at' => $now->modify('-90 minutes')], // expired
        ['hash' => 'hash3', 'created_at' => $now->modify('-5 minutes')],  // valid
        ['hash' => 'hash4', 'created_at' => $now->modify('-2 hours')],    // expired
    ];

    $validTokens = $manager->filterExpired($tokens);

    expect($validTokens)->toHaveCount(2)
        ->and($validTokens[0]['hash'])->toBe('hash1')
        ->and($validTokens[1]['hash'])->toBe('hash3');

    $clock->travel('+31 minutes');

    expect($manager->filterExpired($tokens))->toHaveCount(1);
});

it('reports a token expired from its expiry instant onwards', function () {
    $clock = new FakeClock('2026-01-01 12:00:00');
    $manager = new RememberTokenManager($clock);
    $expiresAt = new DateTimeImmutable('2026-01-01 12:10:00');

    expect($manager->hasExpired($expiresAt))->toBeFalse();

    $clock->travel('+10 minutes');

    expect($manager->hasExpired($expiresAt))->toBeTrue();
});

it('returns the time until a token expires as a Duration of at least one minute', function () {
    $manager = new RememberTokenManager(new FakeClock('2026-01-01 12:00:00'));

    expect($manager->timeUntil(new DateTimeImmutable('2026-01-01 12:30:00')))->toEqual(Duration::fromMinutes(30))
        ->and($manager->timeUntil(new DateTimeImmutable('2026-01-01 12:01:30')))->toEqual(Duration::fromSeconds(120))
        ->and($manager->timeUntil(new DateTimeImmutable('2026-01-01 12:01:00')))->toEqual(Duration::fromSeconds(60))
        ->and($manager->timeUntil(new DateTimeImmutable('2026-01-01 12:00:01')))->toEqual(Duration::fromSeconds(60))
        ->and($manager->timeUntil(new DateTimeImmutable('2026-01-01 11:00:00')))->toEqual(Duration::fromSeconds(60));
});

it('uses a 30 day lifetime when none is given', function () {
    $manager = new RememberTokenManager(new FakeClock('2026-01-01 12:00:00'));

    expect(Durations::toSeconds($manager->lifetime()))->toBe(2_592_000);
});

it('expires a remember token the lifetime Duration after it is issued', function () {
    $manager = new RememberTokenManager(
        new FakeClock('2026-01-01 12:00:00'),
        lifetime: Duration::fromMinutes(90),
    );

    expect($manager->expiresAt())->toEqual(new DateTimeImmutable('2026-01-01 13:30:00'));
});

it('keeps the lifetime exact across a daylight saving change', function (string $start) {
    $clock = new FakeClock($start . ' America/New_York');
    $manager = new RememberTokenManager($clock);
    $createdAt = $clock->now();

    expect($manager->expiresAt()->getTimestamp() - $createdAt->getTimestamp())->toBe(2_592_000);

    $clock->setNow($createdAt->setTimestamp($createdAt->getTimestamp() + 2_592_000));
    expect($manager->isExpired($createdAt))->toBeFalse();

    $clock->setNow($createdAt->setTimestamp($createdAt->getTimestamp() + 2_592_001));
    expect($manager->isExpired($createdAt))->toBeTrue();
})->with([
    'autumn change' => '2026-10-20 12:00:00',
    'spring change' => '2026-02-20 12:00:00',
]);
