<?php

declare(strict_types=1);

namespace Marko\Testing\Fake;

use DateMalformedStringException;
use Marko\Cache\Contracts\LockFactoryInterface;
use Marko\Cache\Contracts\LockInterface;
use Marko\Cache\Exceptions\LockException;
use Marko\Cache\Lock\LockFactory;
use Marko\Cache\Lock\LockScope;
use Marko\Testing\Exceptions\AssertionFailedException;
use Marko\Testing\Fake\Cache\RecordingLockStore;
use Marko\Testing\Http\AssertionCounter;
use Random\RandomException;
use Time\Duration;

/**
 * A real LockFactory over an in-memory store, for tests that need no wiring.
 * It records which locks were acquired and released, and its sleeper moves
 * its clock, so block() ends with a timeout at once instead of waiting.
 *
 * To simulate a lock held elsewhere, acquire it from the same factory before
 * the code under test runs:
 *
 *     $factory = new FakeLockFactory();
 *     $factory->create('report', Duration::fromSeconds(60))->acquire();
 *
 *     // ReportService creates its own 'report' lock and cannot acquire it.
 *     $generated = new ReportService($factory)->generate();
 *
 *     expect($generated)->toBeFalse();
 */
readonly class FakeLockFactory implements LockFactoryInterface
{
    public FakeClock $clock;

    public FakeSleeper $sleeper;

    private RecordingLockStore $store;

    private LockFactory $factory;

    /**
     * @throws DateMalformedStringException
     */
    public function __construct(
        ?FakeClock $clock = null,
        LockScope $scope = LockScope::Process,
    ) {
        $this->clock = $clock ?? new FakeClock();
        $this->sleeper = FakeSleeper::advancing($this->clock);
        $this->store = new RecordingLockStore($this->clock, $scope);
        $this->factory = new LockFactory($this->store, $this->clock, $this->sleeper);
    }

    /**
     * @throws LockException|RandomException
     */
    public function create(
        string $name,
        Duration $expiresAfter,
    ): LockInterface {
        return $this->factory->create($name, $expiresAfter);
    }

    /**
     * @throws LockException
     */
    public function restore(
        string $name,
        string $owner,
    ): LockInterface {
        return $this->factory->restore($name, $owner);
    }

    public function scope(): LockScope
    {
        return $this->factory->scope();
    }

    /**
     * @throws AssertionFailedException
     */
    public function assertAcquired(
        string $name,
    ): void {
        if (in_array($name, $this->store->acquired, true)) {
            AssertionCounter::passed();

            return;
        }

        throw AssertionFailedException::expectedLockAcquired(name: $name, acquired: $this->store->acquired);
    }

    /**
     * @throws AssertionFailedException
     */
    public function assertNotAcquired(
        string $name,
    ): void {
        if (!in_array($name, $this->store->acquired, true)) {
            AssertionCounter::passed();

            return;
        }

        throw AssertionFailedException::unexpectedLockAcquired($name);
    }

    /**
     * Passes when the lock was released, by its owner or with forceRelease(),
     * and is not held now. A lock that only expired does not count.
     *
     * @throws AssertionFailedException
     */
    public function assertReleased(
        string $name,
    ): void {
        $problem = $this->releaseProblem($name);

        if ($problem === null) {
            AssertionCounter::passed();

            return;
        }

        throw AssertionFailedException::expectedLockReleased(
            name: $name,
            problem: $problem,
            acquired: $this->store->acquired,
        );
    }

    private function releaseProblem(
        string $name,
    ): ?string {
        $isHeld = $this->store->currentOwner($name) !== null;

        if (in_array($name, $this->store->released, true)) {
            return $isHeld ? 'was released but is held again' : null;
        }

        if ($isHeld) {
            return 'is still held';
        }

        return in_array($name, $this->store->acquired, true)
            ? 'only expired and was never released'
            : 'was never acquired or released';
    }
}
