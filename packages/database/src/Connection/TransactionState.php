<?php

declare(strict_types=1);

namespace Marko\Database\Connection;

use Marko\Database\Entity\EntityRollbackLog;

/**
 * Tracks transaction nesting depth and the after-commit/after-rollback
 * callbacks registered at each level.
 *
 * Drivers own the SQL (BEGIN, SAVEPOINT, RELEASE, ROLLBACK TO) and call
 * this class after each statement succeeds, so depth and callbacks stay
 * consistent across PostgreSQL and MySQL.
 *
 * - Committing an inner level hands its callbacks to the parent level.
 * - Committing the outermost level runs the after-commit callbacks.
 * - Rolling back a level discards its after-commit callbacks and runs its
 *   after-rollback callbacks.
 *
 * Callbacks run after the level has been removed, so a callback that opens
 * a new transaction starts from a clean state. An exception thrown by a
 * callback propagates and the remaining callbacks for that level do not run.
 *
 * Each level also holds a log of the entities saved in it (see EntityRollbackInterface). A level
 * that ends without committing puts its entities back: rollback() before it runs the callbacks, so
 * a callback sees the entities as they were before the save and one that throws does not stop the
 * restore, and discard() and clear() without running any callback. A level that commits or is
 * discarded inside an enclosing one hands its log to that level; the outermost commit drops it.
 *
 * A lost marker records that the connection under the open transaction was
 * lost. It is only set while a level is open and clears itself once the last
 * level is closed (commit, rollback, discard or clear), so the caller must
 * close every level before the connection is used again.
 */
class TransactionState
{
    /**
     * @var list<array{commit: list<callable>, rollback: list<callable>, entities: ?EntityRollbackLog}>
     */
    private array $levels = [];

    private bool $lost = false;

    public function level(): int
    {
        return count($this->levels);
    }

    /**
     * Record that the connection under the open transaction was lost.
     */
    public function markLost(): void
    {
        if ($this->levels === []) {
            return;
        }

        $this->lost = true;
    }

    public function isLost(): bool
    {
        return $this->lost;
    }

    public function begin(): void
    {
        $this->levels[] = ['commit' => [], 'rollback' => [], 'entities' => null];
    }

    /**
     * The log of the entities saved in the innermost open level, or null outside a transaction.
     */
    public function entityRollbackLog(): ?EntityRollbackLog
    {
        if ($this->levels === []) {
            return null;
        }

        return $this->levels[array_key_last($this->levels)]['entities'] ??= new EntityRollbackLog();
    }

    /**
     * Run the callback after the outermost transaction commits, or now when
     * no transaction is open.
     */
    public function afterCommit(
        callable $callback,
    ): void {
        if ($this->levels === []) {
            $callback();

            return;
        }

        $this->levels[array_key_last($this->levels)]['commit'][] = $callback;
    }

    /**
     * Run the callback if the current level (or a level enclosing it) rolls
     * back. Outside a transaction there is nothing to roll back, so the
     * callback is not kept.
     */
    public function afterRollback(
        callable $callback,
    ): void {
        if ($this->levels === []) {
            return;
        }

        $this->levels[array_key_last($this->levels)]['rollback'][] = $callback;
    }

    /**
     * Close the current level after a successful COMMIT or RELEASE SAVEPOINT.
     */
    public function commit(): void
    {
        $closed = array_pop($this->levels);
        $this->clearLostWhenIdle();

        if ($closed === null) {
            return;
        }

        if ($this->levels !== []) {
            $parent = array_key_last($this->levels);
            $this->levels[$parent]['commit'] = [...$this->levels[$parent]['commit'], ...$closed['commit']];
            $this->levels[$parent]['rollback'] = [...$this->levels[$parent]['rollback'], ...$closed['rollback']];
            $this->handUpEntities($closed['entities']);

            return;
        }

        foreach ($closed['commit'] as $callback) {
            $callback();
        }
    }

    /**
     * Close the current level after a successful ROLLBACK or ROLLBACK TO SAVEPOINT. The entities
     * saved in the level are restored first, then its after-rollback callbacks run.
     */
    public function rollback(): void
    {
        $closed = array_pop($this->levels);
        $this->clearLostWhenIdle();

        if ($closed === null) {
            return;
        }

        $closed['entities']?->restore();

        foreach ($closed['rollback'] as $callback) {
            $callback();
        }
    }

    /**
     * Run the after-commit callbacks queued at every open level, outermost
     * level first, as though the outermost transaction had committed, and
     * forget them. No level is closed and nothing is committed; after-rollback
     * callbacks stay registered.
     *
     * Used by tests that wrap each case in a transaction that is always rolled
     * back, so the callbacks the code under test queued can still be asserted on.
     */
    public function runAfterCommitCallbacks(): void
    {
        // Only the callbacks queued when the call starts run; one registered by
        // a running callback stays queued. Each callback is removed before it
        // runs, so an exception leaves the rest queued and never re-runs one.
        $pending = array_map(static fn (array $level): int => count($level['commit']), $this->levels);

        foreach ($pending as $index => $count) {
            for ($i = 0; $i < $count; $i++) {
                $callback = array_shift($this->levels[$index]['commit']);

                if ($callback !== null) {
                    $callback();
                }
            }
        }
    }

    /**
     * Drop the current level without running any of its callbacks. Used when
     * the statement that would close the level failed. Its entities go to the enclosing level, or
     * are restored when it was the outermost one.
     */
    public function discard(): void
    {
        $closed = array_pop($this->levels);
        $this->clearLostWhenIdle();

        if ($closed === null) {
            return;
        }

        if ($this->levels === []) {
            $closed['entities']?->restore();

            return;
        }

        $this->handUpEntities($closed['entities']);
    }

    /**
     * Drop every level without running callbacks. The entities saved in them are restored,
     * innermost level first.
     */
    public function clear(): void
    {
        $levels = array_reverse($this->levels);
        $this->levels = [];
        $this->lost = false;

        foreach ($levels as $level) {
            $level['entities']?->restore();
        }
    }

    /**
     * Give the enclosing level the log of a level that did not roll back.
     */
    private function handUpEntities(
        ?EntityRollbackLog $closed,
    ): void {
        if ($closed !== null) {
            $this->entityRollbackLog()?->absorb($closed);
        }
    }

    private function clearLostWhenIdle(): void
    {
        if ($this->levels === []) {
            $this->lost = false;
        }
    }
}
