<?php

declare(strict_types=1);

use Marko\Testing\Exceptions\AssertionFailedException;
use Marko\Testing\Fake\FakeCache;
use Marko\Testing\Fake\FakeClock;
use Time\Duration;

it('passes assertPut for a stored value and checks it with the callback', function (): void {
    $cache = new FakeCache();

    $cache->set('user:1', ['name' => 'Ada']);

    $cache->assertPut('user:1');
    $cache->assertPut('user:1', fn (array $value): bool => $value['name'] === 'Ada');

    expect($cache->has('user:1'))->toBeTrue();
});

it('fails assertPut with the keys the cache holds', function (): void {
    $cache = new FakeCache();
    $cache->set('user:1', 'Ada');
    $cache->set('user:2', 'Grace');

    $exception = null;

    try {
        $cache->assertPut('user:3');
    } catch (AssertionFailedException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(AssertionFailedException::class)
        ->and($exception->getMessage())->toContain('user:3')
        ->and($exception->getContext())->toContain('user:1')
        ->toContain('user:2');
});

it('leaves an expired key out of the keys a failure lists', function (): void {
    $clock = new FakeClock('2026-01-01 12:00:00');
    $cache = new FakeCache($clock);
    $cache->set('user:old', 'Ada', Duration::fromSeconds(60));
    $cache->set('user:new', 'Grace');
    $clock->travel('+2 minutes');

    $exception = null;

    try {
        $cache->assertPut('user:3');
    } catch (AssertionFailedException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(AssertionFailedException::class)
        ->and($exception->getContext())->toContain('user:new')
        ->not->toContain('user:old');
});

it('fails assertPut with the type and a dump of a value the callback rejects', function (): void {
    $cache = new FakeCache();
    $cache->set('user:1', ['name' => 'Ada']);

    $exception = null;

    try {
        $cache->assertPut('user:1', fn (array $value): bool => $value['name'] === 'Grace');
    } catch (AssertionFailedException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(AssertionFailedException::class)
        ->and($exception->getMessage())->toContain('user:1')
        ->and($exception->getContext())->toContain('array')
        ->toContain('Ada');
});

it('passes assertMissing after a delete and after expiry', function (): void {
    $clock = new FakeClock('2026-01-01 12:00:00');
    $cache = new FakeCache($clock);
    $cache->set('deleted', 1);
    $cache->set('expiring', 2, Duration::fromSeconds(10));

    $cache->delete('deleted');
    $clock->travel('+11 seconds');

    $cache->assertMissing('never-stored');
    $cache->assertMissing('deleted');
    $cache->assertMissing('expiring');

    expect($cache->has('deleted'))->toBeFalse();
});

it('fails assertMissing for a stored key', function (): void {
    $cache = new FakeCache();
    $cache->set('user:1', 'Ada');

    $exception = null;

    try {
        $cache->assertMissing('user:1');
    } catch (AssertionFailedException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(AssertionFailedException::class)
        ->and($exception->getMessage())->toContain('user:1')
        ->and($exception->getContext())->toContain('user:1');
});

it('keeps a value without a ttl unless a default ttl is given', function (): void {
    $clock = new FakeClock('2026-01-01 12:00:00');
    $forever = new FakeCache($clock);
    $expiring = new FakeCache($clock, Duration::fromSeconds(30));

    $forever->set('key', 'value');
    $expiring->set('key', 'value');
    $clock->travel('+1 year');

    expect($forever->get('key'))->toBe('value')
        ->and($expiring->has('key'))->toBeFalse();
});

it('expires values on the given clock', function (): void {
    $clock = new FakeClock('2026-01-01 12:00:00');
    $cache = new FakeCache($clock);

    $cache->set('token', 'abc', Duration::fromSeconds(60));
    $clock->travel('+60 seconds');
    $stillThere = $cache->get('token');
    $clock->travel('+1 second');

    expect($stillThere)->toBe('abc')
        ->and($cache->has('token'))->toBeFalse()
        ->and($cache->get('token', 'gone'))->toBe('gone');
});

it('stores values without any wiring', function (): void {
    $cache = new FakeCache();

    $cache->set('greeting', 'hello');

    expect($cache->get('greeting'))->toBe('hello')
        ->and($cache->has('greeting'))->toBeTrue()
        ->and($cache->has('other'))->toBeFalse();
});
