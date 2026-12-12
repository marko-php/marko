<?php

declare(strict_types=1);

namespace Marko\Webhook\Tests\Receiving;

use Marko\Cache\Contracts\CacheInterface;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Webhook\Receiving\CacheReplayGuard;
use Time\Duration;

describe('CacheReplayGuard', function (): void {
    it('claims a delivery ID the first time and rejects it afterwards', function (): void {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('increment')->willReturnOnConsecutiveCalls(1, 2);
        $guard = new CacheReplayGuard($cache);

        expect($guard->claim('delivery-1', 600))->toBeTrue()
            ->and($guard->claim('delivery-1', 600))->toBeFalse();
    });

    it('increments a hashed key with the given TTL so any sender-chosen ID is a valid cache key', function (): void {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->once())
            ->method('increment')
            ->with('webhook.seen.' . hash('sha256', 'id/with:{reserved}@chars'), Duration::fromSeconds(600))
            ->willReturn(1);

        expect(new CacheReplayGuard($cache)->claim('id/with:{reserved}@chars', 600))->toBeTrue();
    });

    it('throws InvalidDurationException naming the source for a negative ttl in claim', function (): void {
        $guard = new CacheReplayGuard($this->createStub(CacheInterface::class));

        expect(fn (): bool => $guard->claim('delivery-1', -1))
            ->toThrow(InvalidDurationException::class, 'CacheReplayGuard::claim() $ttl');
    });
});
