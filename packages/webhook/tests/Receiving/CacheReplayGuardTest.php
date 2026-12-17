<?php

declare(strict_types=1);

namespace Marko\Webhook\Tests\Receiving;

use Marko\Cache\Contracts\CacheInterface;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Testing\Fake\FakeCache;
use Marko\Testing\Fake\FakeClock;
use Marko\Webhook\Receiving\CacheReplayGuard;
use Time\Duration;

describe('CacheReplayGuard', function (): void {
    it('claims a delivery ID the first time and rejects it afterwards', function (): void {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('increment')->willReturnOnConsecutiveCalls(1, 2);
        $guard = new CacheReplayGuard($cache);

        expect($guard->claim('delivery-1', Duration::fromSeconds(600)))->toBeTrue()
            ->and($guard->claim('delivery-1', Duration::fromSeconds(600)))->toBeFalse();
    });

    it('claims a webhook id in the cache for the given Duration', function (): void {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->once())
            ->method('increment')
            ->with('webhook.seen.' . hash('sha256', 'id/with:{reserved}@chars'), Duration::fromSeconds(600))
            ->willReturn(1);

        expect(
            new CacheReplayGuard($cache)->claim('id/with:{reserved}@chars', Duration::fromSeconds(600)),
        )->toBeTrue();
    });

    it('rejects a negative ttl', function (): void {
        $cache = new FakeCache(new FakeClock('2026-01-01 12:00:00 UTC'));
        $guard = new CacheReplayGuard($cache);

        expect(fn (): bool => $guard->claim('delivery-1', Duration::fromSeconds(600)->negate()))
            ->toThrow(InvalidDurationException::class);
    });
});
