<?php

declare(strict_types=1);

use Marko\Queue\CacheRestartSignal;
use Marko\Queue\Exceptions\QueueException;
use Marko\Queue\RestartSignalInterface;
use Marko\Testing\Fake\FakeCache;
use Marko\Testing\Fake\FakeClock;
use Time\Duration;

describe('CacheRestartSignal', function (): void {
    it('implements RestartSignalInterface', function (): void {
        expect(new CacheRestartSignal(new FakeCache()))->toBeInstanceOf(RestartSignalInterface::class);
    });

    it('returns null before any restart was requested', function (): void {
        expect(new CacheRestartSignal(new FakeCache())->current())->toBeNull();
    });

    it('stores a new token that another instance on the same cache reads', function (): void {
        $cache = new FakeCache();
        $writer = new CacheRestartSignal($cache);
        $reader = new CacheRestartSignal($cache);

        $writer->request();

        expect($reader->current())->toBeString()->not->toBeEmpty()
            ->and($reader->current())->toBe($writer->current());
    });

    it('stores a different token on every request', function (): void {
        $signal = new CacheRestartSignal(new FakeCache());

        $signal->request();
        $first = $signal->current();
        $signal->request();

        expect($signal->current())->not->toBe($first);
    });

    it('stores the token without an expiry, so it outlives the default ttl', function (): void {
        $clock = new FakeClock();
        $cache = new FakeCache($clock, Duration::fromSeconds(60));
        $signal = new CacheRestartSignal($cache);

        $signal->request();
        $token = $signal->current();
        $clock->travel('+30 days');

        expect($signal->current())->toBe($token)
            ->and($cache->getItem(CacheRestartSignal::KEY)->expiresAt())->toBeNull();
    });

    it('throws when the cache refuses to store the token', function (): void {
        $cache = new class () extends FakeCache
        {
            public function forever(
                string $key,
                mixed $value,
            ): bool {
                return false;
            }
        };

        try {
            new CacheRestartSignal($cache)->request();
            $this->fail('A refused write must throw.');
        } catch (QueueException $e) {
            expect($e->getMessage())->toContain(CacheRestartSignal::KEY)
                ->and($e->getSuggestion())->toContain('cache');
        }
    });

    it('throws when the cache holds something other than a token string', function (): void {
        $cache = new FakeCache();
        $cache->forever(CacheRestartSignal::KEY, ['not', 'a', 'token']);

        try {
            new CacheRestartSignal($cache)->current();
            $this->fail('A non-string token must throw.');
        } catch (QueueException $e) {
            expect($e->getMessage())->toContain(CacheRestartSignal::KEY)
                ->and($e->getContext())->toContain('array');
        }
    });
});
