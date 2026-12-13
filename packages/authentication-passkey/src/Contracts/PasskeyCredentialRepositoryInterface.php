<?php

declare(strict_types=1);

namespace Marko\AuthenticationPasskey\Contracts;

use Marko\AuthenticationPasskey\Entity\PasskeyCredential;
use Marko\Database\Exceptions\EntityException;
use Marko\Database\Exceptions\RepositoryException;

/**
 * Stores registered passkeys. The default binding, PasskeyCredentialRepository,
 * keeps them in the passkey_credentials table through marko/database.
 */
interface PasskeyCredentialRepositoryInterface
{
    /**
     * The passkey with this base64url credential id, or null.
     *
     * Read from the primary database when the connection splits reads, so a
     * deleted or just-used passkey is never seen stale.
     */
    public function findByCredentialId(
        string $id,
    ): ?PasskeyCredential;

    /**
     * Store the credential's signCount and lastUsedAt only if the stored sign
     * count still equals $previousSignCount. False when another sign-in changed
     * it first (or the passkey was deleted). Throws when the credential's key
     * differs from the one it was loaded with, because the update would write to
     * another passkey's row.
     *
     * @throws EntityException|RepositoryException
     */
    public function recordUse(
        PasskeyCredential $credential,
        int $previousSignCount,
    ): bool;

    /**
     * Every passkey of one user of one provider, oldest first.
     *
     * @return list<PasskeyCredential>
     */
    public function forUser(
        string $provider,
        int|string $userId,
    ): array;

    /**
     * Insert a new passkey or update a stored one.
     */
    public function save(
        PasskeyCredential $credential,
    ): void;

    /**
     * Throws when the credential's key differs from the one it was loaded with.
     *
     * @throws EntityException|RepositoryException
     */
    public function delete(
        PasskeyCredential $credential,
    ): void;
}
