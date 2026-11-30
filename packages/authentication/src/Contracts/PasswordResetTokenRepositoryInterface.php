<?php

declare(strict_types=1);

namespace Marko\Authentication\Contracts;

use DateTimeImmutable;
use Marko\Authentication\PasswordReset\PasswordResetTokenRecord;

/**
 * Stores password reset token hashes, one per user, keyed by auth identifier.
 *
 * Expiry is checked by PasswordResetBroker, so every storage behaves the same.
 * Hash comparison and single use happen in consume(), which must be atomic.
 */
interface PasswordResetTokenRepositoryInterface
{
    /**
     * Store a token hash for the user, replacing any token the user already has.
     */
    public function store(
        int|string $userId,
        string $tokenHash,
        DateTimeImmutable $createdAt,
    ): void;

    public function find(
        int|string $userId,
    ): ?PasswordResetTokenRecord;

    /**
     * Delete the user's token when its hash equals $tokenHash, and return the record that was deleted.
     *
     * Returns null, deleting nothing, when the user has no token, the hash differs, or another request already
     * consumed it. Of any number of concurrent calls for one token exactly one returns the record, and the check
     * reads the authoritative copy (the primary database, never a lagging replica), so a spent token is never
     * redeemable twice. The record is returned whether or not it has expired: the broker rejects expired ones.
     */
    public function consume(
        int|string $userId,
        string $tokenHash,
    ): ?PasswordResetTokenRecord;

    public function delete(
        int|string $userId,
    ): void;

    /**
     * Delete every token created before $before, returning how many were deleted.
     */
    public function deleteExpired(
        DateTimeImmutable $before,
    ): int;
}
