<?php

declare(strict_types=1);

use Marko\Cache\AbstractInMemoryCache;
use Marko\Testing\Fake\FakeClock;
use Psr\Clock\ClockInterface;
use Time\Duration;

class InMemoryTestCache extends AbstractInMemoryCache
{
    public function __construct(
        ClockInterface $clock,
        private readonly Duration $ttl,
    ) {
        parent::__construct($clock);
    }

    protected function defaultTtl(): Duration
    {
        return $this->ttl;
    }
}

describe('AbstractInMemoryCache', function (): void {
    beforeEach(function (): void {
        $this->clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $this->cache = new InMemoryTestCache($this->clock, Duration::fromSeconds(60));
    });

    it('stores, expires and deletes values in memory with the default ttl of the subclass', function (): void {
        $this->cache->set('kept', 'value');
        $this->cache->set('removed', 'value');
        $this->cache->delete('removed');

        $this->clock->travel('+60 seconds');
        $heldAtEnd = $this->cache->get('kept');
        $this->clock->travel('+1 second');

        expect($heldAtEnd)->toBe('value')
            ->and($this->cache->get('kept'))->toBeNull()
            ->and($this->cache->has('kept'))->toBeFalse()
            ->and($this->cache->get('removed', 'gone'))->toBe('gone');
    });

    it('increments and adds like every cache driver', function (): void {
        $first = $this->cache->increment('hits', Duration::fromSeconds(10));
        $this->clock->travel('+5 seconds');
        $second = $this->cache->increment('hits', Duration::fromSeconds(10));
        $this->clock->travel('+5 seconds');
        $atExpiry = $this->cache->get('hits');
        $this->clock->travel('+1 second');

        expect($first)->toBe(1)
            ->and($second)->toBe(2)
            ->and($atExpiry)->toBe(2)
            ->and($this->cache->get('hits'))->toBeNull()
            ->and($this->cache->add('once', 'first'))->toBeTrue()
            ->and($this->cache->add('once', 'second'))->toBeFalse()
            ->and($this->cache->get('once'))->toBe('first');
    });
});
