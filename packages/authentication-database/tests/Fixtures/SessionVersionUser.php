<?php

declare(strict_types=1);

namespace Marko\Authentication\Database\Tests\Fixtures;

use DateTimeImmutable;
use Marko\Authentication\HasSessionVersionInterface;
use Marko\Testing\Fake\FakeAuthenticatable;

/**
 * A user whose session version and remember token come from a users table row.
 */
class SessionVersionUser extends FakeAuthenticatable implements HasSessionVersionInterface
{
    public function __construct(
        int|string $id,
        private string $sessionVersion,
        string $password = 'hashed-password',
        ?string $rememberToken = null,
        ?DateTimeImmutable $rememberTokenExpiresAt = null,
    ) {
        parent::__construct(
            id: $id,
            password: $password,
            rememberToken: $rememberToken,
            rememberTokenExpiresAt: $rememberTokenExpiresAt,
        );
    }

    public function getSessionVersion(): string
    {
        return $this->sessionVersion;
    }

    public function setSessionVersion(
        string $version,
    ): void {
        $this->sessionVersion = $version;
    }
}
