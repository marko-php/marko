<?php

declare(strict_types=1);

namespace Marko\Cache\Lock;

use Marko\Cache\Contracts\LockInterface;
use Marko\Cache\Contracts\LockStoreInterface;
use Marko\Cache\Exceptions\LockException;
use Marko\Cache\Exceptions\LockTimeoutException;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Sleep\SleeperInterface;
use Marko\Core\Time\Durations;
use Psr\Clock\ClockInterface;
use Time\Duration;

/**
 * The lock behaviour every store shares: owner token, expiry validation and
 * the block() wait loop. The store only claims and frees the record.
 */
class Lock implements LockInterface
{
    /**
     * How long block() waits between acquire() attempts.
     */
    public const int RETRY_INTERVAL_MILLISECONDS = 250;

    /**
     * @param Duration|null $expiresAfter The expiry acquire() claims with; null for a lock rebuilt by restore()
     *
     * @throws LockException when the name or owner is empty, or the expiry is below 1 second
     */
    public function __construct(
        private readonly LockStoreInterface $store,
        private readonly ClockInterface $clock,
        private readonly SleeperInterface $sleeper,
        private readonly string $name,
        private readonly string $owner,
        private readonly ?Duration $expiresAfter,
    ) {
        if ($name === '') {
            throw LockException::emptyName();
        }

        if ($owner === '') {
            throw LockException::emptyOwner($name);
        }

        if (
            $expiresAfter !== null
            && $expiresAfter < Duration::fromSeconds(1)
        ) {
            throw LockException::invalidExpiry(name: $name, expiresAfter: $expiresAfter);
        }
    }

    /**
     * @throws LockException when the lock was restored
     */
    public function acquire(): bool
    {
        if ($this->expiresAfter === null) {
            throw LockException::restoredLockCannotAcquire($this->name);
        }

        return $this->store->acquire($this->name, $this->owner, $this->expiresAfter);
    }

    /**
     * @throws LockTimeoutException|LockException|InvalidDurationException
     */
    public function block(
        Duration $wait,
    ): void {
        if ($wait->negative) {
            throw LockException::negativeWait(name: $this->name, wait: $wait);
        }

        $deadline = $this->nowMicroseconds() + Durations::toMilliseconds($wait) * 1_000;

        while (!$this->acquire()) {
            $remainingMilliseconds = intdiv($deadline - $this->nowMicroseconds() + 999, 1_000);

            if ($remainingMilliseconds <= 0) {
                throw LockTimeoutException::forLock(name: $this->name, wait: $wait);
            }

            $this->sleeper->sleep(min(self::RETRY_INTERVAL_MILLISECONDS, $remainingMilliseconds));
        }
    }

    public function release(): bool
    {
        return $this->store->release($this->name, $this->owner);
    }

    public function forceRelease(): void
    {
        $this->store->forceRelease($this->name);
    }

    public function owner(): string
    {
        return $this->owner;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * The clock's time as whole microseconds, so the deadline arithmetic carries no float error.
     */
    private function nowMicroseconds(): int
    {
        return (int) $this->clock->now()->format('Uu');
    }
}
