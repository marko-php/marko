<?php

declare(strict_types=1);

namespace Marko\AuthenticationPasskey\Tests\Fixtures;

use Marko\AuthenticationPasskey\Entity\PasskeyCredential;
use Marko\AuthenticationPasskey\Repository\PasskeyCredentialRepository;

/**
 * Another sign-in with the same passkey lands between this one's read and its
 * write: right after the lookup, the stored sign count moves on by 10.
 */
class ConcurrentUsePasskeyCredentialRepository extends PasskeyCredentialRepository
{
    public function findByCredentialId(
        string $id,
    ): ?PasskeyCredential {
        $passkey = parent::findByCredentialId($id);

        if ($passkey !== null) {
            $this->connection->execute(
                'UPDATE passkey_credentials SET sign_count = sign_count + 10 WHERE id = ?',
                [$passkey->id],
            );
        }

        return $passkey;
    }
}
