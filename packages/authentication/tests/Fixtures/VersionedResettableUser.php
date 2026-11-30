<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Fixtures;

use Marko\Authentication\HasSessionVersionInterface;

/**
 * A user entity that supports password reset and has a session version, so a reset can end its sessions.
 */
class VersionedResettableUser extends ResettableUser implements HasSessionVersionInterface
{
    private string $sessionVersion = '';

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
