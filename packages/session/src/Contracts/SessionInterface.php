<?php

declare(strict_types=1);

namespace Marko\Session\Contracts;

use Marko\Session\Flash\FlashBag;

interface SessionInterface
{
    /**
     * Start the session.
     */
    public function start(): void;

    public bool $started {
        get;
    }

    /**
     * Make the session available for this request without starting it. The
     * first data access (get(), set(), flash(), ...) then starts it. Until
     * then the handler is never called. Called by the session middleware for
     * requests without a session cookie; save(), discard(), destroy() and
     * a reset end the armed state.
     */
    public function arm(): void;

    /**
     * Whether the session can be used: it is started, or armed to start on
     * first access. Check this instead of $started to ask "may I use the
     * session on this request?".
     */
    public function isAvailable(): bool;

    /**
     * Get a value from the session.
     */
    public function get(
        string $key,
        mixed $default = null,
    ): mixed;

    /**
     * Set a value in the session.
     */
    public function set(
        string $key,
        mixed $value,
    ): void;

    /**
     * Check if session has a key.
     */
    public function has(string $key): bool;

    /**
     * Remove a value from the session.
     */
    public function remove(string $key): void;

    /**
     * Clear all session data.
     */
    public function clear(): void;

    /**
     * Get all session data.
     *
     * @return array<string, mixed>
     */
    public function all(): array;

    /**
     * Regenerate the session ID.
     *
     * @param bool $deleteOldSession Whether to delete the old session file
     */
    public function regenerate(bool $deleteOldSession = true): void;

    /**
     * Invalidate and destroy the session.
     */
    public function destroy(): void;

    /**
     * Get the session ID.
     */
    public function getId(): string;

    /**
     * Set the session ID (before start).
     */
    public function setId(string $id): void;

    /**
     * Get the flash bag for flash messages.
     */
    public function flash(): FlashBag;

    /**
     * Save session data and close.
     *
     * Returns false when the changes were dropped because the session no
     * longer exists (another request destroyed it), and true in every other
     * case. It does not promise that the session still exists: with unchanged
     * data nothing is written, so nothing can be dropped and the result is true.
     */
    public function save(): bool;

    /**
     * Whether the session data or id changed since start(). Reading never
     * counts as a modification.
     */
    public function isModified(): bool;

    /**
     * Close the session without persisting anything: no handler write, so a
     * session nobody used leaves no stored record behind.
     */
    public function discard(): void;
}
