<?php

declare(strict_types=1);

use Marko\Cache\Contracts\LockFactoryInterface;
use Marko\Cache\Contracts\LockStoreInterface;
use Marko\Cache\Lock\InMemoryLockStore;
use Marko\Cache\Lock\LockFactory;
use Marko\Cache\Lock\LockScope;
use Marko\Cache\Tests\Support\LockStoreContract;
use Marko\Cache\Tests\Support\LockStoreHarness;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeSleeper;
use Time\Duration;

LockStoreContract::register('InMemoryLockStore', fn (): LockStoreHarness => new class () implements LockStoreHarness
{
    private FakeClock $clock;

    private InMemoryLockStore $store;

    public function __construct()
    {
        $this->clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $this->store = new InMemoryLockStore($this->clock);
    }

    public function store(): LockStoreInterface
    {
        return $this->store;
    }

    public function factory(): LockFactoryInterface
    {
        return new LockFactory($this->store, $this->clock, FakeSleeper::advancing($this->clock));
    }

    public function expire(
        string $name,
    ): void {
        $this->clock->travel('+61 seconds');
    }

    public function expectedScope(): LockScope
    {
        return LockScope::Process;
    }

    public function clockSeconds(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }

    public function cleanUp(): void {}
});

it('holds locks in memory', function (): void {
    $clock = new FakeClock('2026-01-01 12:00:00 UTC');
    $store = new InMemoryLockStore($clock);
    $store->acquire('video:42', 'owner-a', Duration::fromSeconds(10));

    $clock->travel('+9 seconds +999 milliseconds');
    $heldAtEnd = $store->currentOwner('video:42');
    $clock->travel('+1 millisecond');

    expect($heldAtEnd)->toBe('owner-a')
        ->and($store->currentOwner('video:42'))->toBeNull();
});
