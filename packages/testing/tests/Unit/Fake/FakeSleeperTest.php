<?php

declare(strict_types=1);

use Marko\Cache\Exceptions\LockTimeoutException;
use Marko\Cache\Lock\InMemoryLockStore;
use Marko\Cache\Lock\LockFactory;
use Marko\Core\Sleep\SleeperInterface;
use Marko\Database\Connection\TransactionBackoff;
use Marko\Database\Exceptions\DeadlockException;
use Marko\Testing\Exceptions\AssertionFailedException;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeSleeper;
use Time\Duration;

it('implements the core sleeper interface', function (): void {
    expect(new FakeSleeper())->toBeInstanceOf(SleeperInterface::class);
});

it('serves as the sleeper for both cache locks and transaction backoff', function (): void {
    $sleeper = new FakeSleeper();
    $clock = new FakeClock();
    $lock = new LockFactory(new InMemoryLockStore($clock), $clock, $sleeper)->create(
        'report',
        Duration::fromSeconds(10),
    );
    $conflict = DeadlockException::fromDriverError(
        previous: new PDOException(
            'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock',
        ),
        sql: 'UPDATE items SET name = ?',
        bindings: [],
    );

    $lock->block(Duration::fromSeconds(1));
    new TransactionBackoff($sleeper)->wait(1, 25, $conflict);

    expect($lock->owner())->not->toBe('')
        ->and($sleeper->sleeps)->toBe([25]);
});

it('records each sleep in milliseconds without sleeping', function (): void {
    $sleeper = new FakeSleeper();
    $started = hrtime(true);

    $sleeper->sleep(60_000);
    $sleeper->sleep(0);

    expect($sleeper->sleeps)->toBe([60_000, 0])
        ->and((hrtime(true) - $started) / 1_000_000)->toBeLessThan(30_000.0);
});

it('moves the clock forward by each sleep', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00');
    $sleeper = FakeSleeper::advancing($clock);

    $sleeper->sleep(250);
    $sleeper->sleep(1_500);

    expect($clock->now()->format('Y-m-d H:i:s.v'))->toBe('2026-01-01 00:00:01.750');
});

it('records the sleeps while it moves the clock', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00');
    $sleeper = FakeSleeper::advancing($clock);

    $sleeper->sleep(250);
    $sleeper->sleep(1_500);

    $sleeper->assertSlept(250, 1_500);
    expect($sleeper->sleeps)->toBe([250, 1_500]);
});

it('leaves the clock alone for zero or negative milliseconds', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00');
    $sleeper = FakeSleeper::advancing($clock);

    $sleeper->sleep(0);
    $sleeper->sleep(-500);

    expect($clock->now()->format('Y-m-d H:i:s.v'))->toBe('2026-01-01 00:00:00.000')
        ->and($sleeper->sleeps)->toBe([0, -500]);
});

it('lets Lock::block() time out after the wait', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00');
    $factory = new LockFactory(new InMemoryLockStore($clock), $clock, FakeSleeper::advancing($clock));
    $factory->create('report', Duration::fromSeconds(30))->acquire();
    $waiter = $factory->create('report', Duration::fromSeconds(30));

    expect(fn () => $waiter->block(Duration::fromSeconds(2)))
        ->toThrow(LockTimeoutException::class)
        ->and($clock->now()->getTimestamp() - new DateTimeImmutable('2026-01-01 00:00:00')->getTimestamp())
        ->toBeGreaterThanOrEqual(2);
});

it('passes assertSlept when the recorded delays match', function (): void {
    $sleeper = new FakeSleeper();
    $sleeper->sleep(10);
    $sleeper->sleep(20);

    $sleeper->assertSlept(10, 20);

    expect($sleeper->sleeps)->toBe([10, 20]);
});

it('fails assertSlept when the recorded delays differ', function (): void {
    $sleeper = new FakeSleeper();
    $sleeper->sleep(10);

    expect(fn () => $sleeper->assertSlept(10, 20))
        ->toThrow(AssertionFailedException::class, 'Expected sleeps of [10, 20] ms but slept [10] ms.');
});

it('passes assertNotSlept when nothing was recorded', function (): void {
    $sleeper = new FakeSleeper();

    $sleeper->assertNotSlept();

    expect($sleeper->sleeps)->toBe([]);
});

it('fails assertNotSlept after a sleep', function (): void {
    $sleeper = new FakeSleeper();
    $sleeper->sleep(0);

    expect(fn () => $sleeper->assertNotSlept())
        ->toThrow(AssertionFailedException::class, 'Expected no sleeps but slept [0] ms.');
});

it('forgets recorded sleeps on clear', function (): void {
    $sleeper = new FakeSleeper();
    $sleeper->sleep(10);

    $sleeper->clear();

    $sleeper->assertNotSlept();
    expect($sleeper->sleeps)->toBe([]);
});
