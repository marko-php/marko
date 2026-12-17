<?php

declare(strict_types=1);

namespace Marko\Testing\Fake\Cache;

use Marko\Cache\Lock\InMemoryLockStore;
use Marko\Cache\Lock\LockScope;
use Marko\Core\Exceptions\InvalidDurationException;
use Psr\Clock\ClockInterface;
use Time\Duration;

/**
 * The in-memory lock store of FakeLockFactory. It records which locks were
 * acquired and released, and reports the scope the test chose, so code that
 * refuses a lock excluding one process can be tested.
 */
class RecordingLockStore extends InMemoryLockStore
{
    /** @var list<string> Names, one entry per successful acquire */
    public private(set) array $acquired = [];

    /** @var list<string> Names, one entry per release or forced release */
    public private(set) array $released = [];

    public function __construct(
        ClockInterface $clock,
        private readonly LockScope $scope = LockScope::Process,
    ) {
        parent::__construct($clock);
    }

    /**
     * @throws InvalidDurationException
     */
    public function acquire(
        string $name,
        string $owner,
        Duration $expiresAfter,
    ): bool {
        $acquired = parent::acquire($name, $owner, $expiresAfter);

        if ($acquired) {
            $this->acquired[] = $name;
        }

        return $acquired;
    }

    public function release(
        string $name,
        string $owner,
    ): bool {
        $released = parent::release($name, $owner);

        if ($released) {
            $this->released[] = $name;
        }

        return $released;
    }

    public function forceRelease(
        string $name,
    ): void {
        parent::forceRelease($name);

        $this->released[] = $name;
    }

    public function scope(): LockScope
    {
        return $this->scope;
    }
}
