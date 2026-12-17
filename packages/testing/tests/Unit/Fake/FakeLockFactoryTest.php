<?php

declare(strict_types=1);

use Marko\Cache\Contracts\LockFactoryInterface;
use Marko\Cache\Exceptions\LockTimeoutException;
use Marko\Cache\Lock\LockScope;
use Marko\Testing\Exceptions\AssertionFailedException;
use Marko\Testing\Fake\FakeLockFactory;
use Time\Duration;

describe('FakeLockFactory', function (): void {
    it('excludes a second owner until the lock is released', function (): void {
        $factory = new FakeLockFactory();
        $first = $factory->create('report', Duration::fromSeconds(10));
        $second = $factory->create('report', Duration::fromSeconds(10));

        $firstAcquired = $first->acquire();
        $secondWhileHeld = $second->acquire();
        $first->release();
        $secondAfterRelease = $second->acquire();

        expect($factory)->toBeInstanceOf(LockFactoryInterface::class)
            ->and($firstAcquired)->toBeTrue()
            ->and($secondWhileHeld)->toBeFalse()
            ->and($secondAfterRelease)->toBeTrue();
    });

    it('lets a lock expire when its clock moves', function (): void {
        $factory = new FakeLockFactory();
        $first = $factory->create('report', Duration::fromSeconds(10));
        $second = $factory->create('report', Duration::fromSeconds(10));
        $first->acquire();

        $factory->clock->travel('+9 seconds');
        $beforeExpiry = $second->acquire();
        $factory->clock->travel('+1 second');
        $afterExpiry = $second->acquire();

        expect($beforeExpiry)->toBeFalse()
            ->and($afterExpiry)->toBeTrue();
    });

    it('ends block() with a timeout without waiting', function (): void {
        $factory = new FakeLockFactory();
        $factory->create('report', Duration::fromSeconds(60))->acquire();
        $waiter = $factory->create('report', Duration::fromSeconds(60));

        expect(fn () => $waiter->block(Duration::fromSeconds(1)))
            ->toThrow(LockTimeoutException::class)
            ->and(array_sum($factory->sleeper->sleeps))->toBe(1000);
    });

    it('passes assertAcquired and assertReleased for a lock that was used', function (): void {
        $factory = new FakeLockFactory();
        $owned = $factory->create('report', Duration::fromSeconds(10));
        $owned->acquire();
        $owned->release();
        $forced = $factory->create('import', Duration::fromSeconds(10));
        $forced->acquire();
        $forced->forceRelease();
        $factory->create('cleanup', Duration::fromSeconds(10))->acquire();

        $factory->assertAcquired('report');
        $factory->assertReleased('report');
        $factory->assertAcquired('import');
        $factory->assertReleased('import');
        $factory->assertNotAcquired('never');

        expect(fn () => $factory->assertNotAcquired('cleanup'))
            ->toThrow(AssertionFailedException::class);
    });

    it('fails assertAcquired with the locks that were acquired', function (): void {
        $factory = new FakeLockFactory();
        $factory->create('report', Duration::fromSeconds(10))->acquire();
        $factory->create('import', Duration::fromSeconds(10))->acquire();

        $exception = null;

        try {
            $factory->assertAcquired('cleanup');
        } catch (AssertionFailedException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(AssertionFailedException::class)
            ->and($exception->getMessage())->toContain("lock 'cleanup' to be acquired")
            ->and($exception->getContext())->toContain('report')
            ->toContain('import');
    });

    it('fails assertReleased for a lock that is held or only expired', function (): void {
        $factory = new FakeLockFactory();
        $factory->create('held', Duration::fromSeconds(10))->acquire();
        $factory->create('expired', Duration::fromSeconds(1))->acquire();
        $factory->clock->travel('+2 seconds');

        expect(fn () => $factory->assertReleased('held'))
            ->toThrow(AssertionFailedException::class, "lock 'held' to be released but it is still held")
            ->and(fn () => $factory->assertReleased('expired'))
            ->toThrow(AssertionFailedException::class, 'only expired')
            ->and(fn () => $factory->assertReleased('unknown'))
            ->toThrow(AssertionFailedException::class, 'never acquired or released');
    });

    it('reports the scope it was given', function (): void {
        $default = new FakeLockFactory();
        $distributed = new FakeLockFactory(scope: LockScope::Distributed);

        expect($default->scope())->toBe(LockScope::Process)
            ->and($distributed->scope())->toBe(LockScope::Distributed);
    });
});
