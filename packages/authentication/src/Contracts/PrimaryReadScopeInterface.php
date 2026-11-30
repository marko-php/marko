<?php

declare(strict_types=1);

namespace Marko\Authentication\Contracts;

/**
 * Runs a read whose answer must never be stale, such as the user a session is
 * validated against, on the primary database instead of a replica that may lag
 * behind the last write.
 *
 * SessionGuard runs the reads that validate an existing session inside
 * onPrimary(), so a session ended by a password reset stays ended. Without a
 * scope the guard reads directly, which is correct when the app has a single
 * database.
 */
interface PrimaryReadScopeInterface
{
    /**
     * Run the callback with every read it makes routed to the primary, and
     * return what the callback returns.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function onPrimary(
        callable $callback,
    ): mixed;
}
