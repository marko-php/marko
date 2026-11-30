<?php

declare(strict_types=1);

namespace Marko\Session\Contracts;

use SessionHandlerInterface as PhpSessionHandlerInterface;
use SessionIdInterface as PhpSessionIdInterface;
use SessionUpdateTimestampHandlerInterface as PhpSessionUpdateTimestampHandlerInterface;

/**
 * Storage backend for sessions.
 *
 * Extends PHP's SessionUpdateTimestampHandlerInterface so that
 * session.use_strict_mode actually applies: PHP calls validateId() before
 * resuming an inbound id and starts a fresh session when it returns false.
 * Without it, PHP adopts any well-formed id a client sends.
 *
 * Extends PHP's SessionIdInterface so the handler creates its own ids through
 * create_sid(). PHP 9 requires the method on every handler, and PHP 8.6 warns
 * about handlers without it.
 */
interface SessionHandlerInterface extends PhpSessionHandlerInterface, PhpSessionIdInterface, PhpSessionUpdateTimestampHandlerInterface
{
    /**
     * Perform garbage collection.
     *
     * @param int $max_lifetime Sessions older than this (in seconds) will be deleted
     * @return int|false Number of sessions deleted, or false on failure
     */
    public function gc(int $max_lifetime): int|false;

    /**
     * Whether the store holds a session with this id that has not expired.
     *
     * Return false for an unknown or expired id: PHP then discards the id and
     * generates a fresh one, so a client can never choose its own session id.
     */
    public function validateId(string $id): bool;

    /**
     * Create a new session id.
     *
     * PHP calls this whenever it needs a new id: the request has none, strict
     * mode rejects an inbound id through validateId(), or regenerate() runs.
     *
     * The id must match /^[a-zA-Z0-9-]{32,128}$/, the format Session::setId()
     * accepts. SessionMiddleware silently drops a cookie outside it, so a
     * nonconforming id loses the session on every request. It must come from a
     * CSPRNG with at least 128 bits; use SessionIdGenerator.
     */
    public function create_sid(): string;

    /**
     * Refresh the expiry of an existing session without rewriting its payload.
     *
     * PHP calls this instead of write() when the session data is unchanged.
     * It must never create a session that does not exist.
     */
    public function updateTimestamp(
        string $id,
        string $data,
    ): bool;
}
