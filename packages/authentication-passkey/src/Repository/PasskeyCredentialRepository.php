<?php

declare(strict_types=1);

namespace Marko\AuthenticationPasskey\Repository;

use Marko\AuthenticationPasskey\Contracts\PasskeyCredentialRepositoryInterface;
use Marko\AuthenticationPasskey\Entity\PasskeyCredential;
use Marko\Database\Connection\PrimaryReadInterface;
use Marko\Database\Exceptions\EntityException;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Database\Repository\Repository;

/**
 * Passkeys in the passkey_credentials table. save() and delete() are the
 * marko/database Repository's own.
 *
 * @extends Repository<PasskeyCredential>
 */
class PasskeyCredentialRepository extends Repository implements PasskeyCredentialRepositoryInterface
{
    protected const string ENTITY_CLASS = PasskeyCredential::class;

    /**
     * @throws EntityException
     */
    public function findByCredentialId(
        string $id,
    ): ?PasskeyCredential {
        return $this->connection instanceof PrimaryReadInterface
            ? $this->connection->onPrimary(fn (): ?PasskeyCredential => $this->findOneBy(['credentialId' => $id]))
            : $this->findOneBy(['credentialId' => $id]);
    }

    /**
     * @throws EntityException|RepositoryException
     */
    public function recordUse(
        PasskeyCredential $credential,
        int $previousSignCount,
    ): bool {
        $this->assertPrimaryKeyUnchanged($credential);

        $quote = $this->connection->quoteIdentifier(...);
        $signCount = $quote($this->metadata->properties['signCount']->columnName);
        $affected = $this->connection->execute(
            sprintf(
                'UPDATE %s SET %s = ?, %s = ? WHERE %s = ? AND %s = ?',
                $quote($this->metadata->tableName),
                $signCount,
                $quote($this->metadata->properties['lastUsedAt']->columnName),
                $quote($this->metadata->properties[$this->metadata->primaryKey]->columnName),
                $signCount,
            ),
            [
                $credential->signCount,
                $this->hydrator->toDatabaseValue($credential->lastUsedAt, $this->metadata->properties['lastUsedAt']),
                $credential->id,
                $previousSignCount,
            ],
        );

        // A counter-less authenticator always reports 0, so there is nothing to compare, and MySQL
        // counts changed rows, so a 0-to-0 update within the same second reports none.
        return $affected > 0
            || $credential->signCount === 0;
    }

    /**
     * @return list<PasskeyCredential>
     * @throws EntityException
     */
    public function forUser(
        string $provider,
        int|string $userId,
    ): array {
        $credentials = $this->findBy(['provider' => $provider, 'userId' => (string) $userId])->toArray();

        usort(
            $credentials,
            static fn (PasskeyCredential $a, PasskeyCredential $b): int => $a->id <=> $b->id,
        );

        return $credentials;
    }
}
