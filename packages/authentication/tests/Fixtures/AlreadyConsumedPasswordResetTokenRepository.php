<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Fixtures;

/**
 * A repository whose find() still returns the token (a lagging replica, a racing request) while consume() reports
 * that someone else already spent it.
 */
class AlreadyConsumedPasswordResetTokenRepository extends InMemoryPasswordResetTokenRepository
{
    public function consume(
        int|string $userId,
        string $tokenHash,
    ): null {
        return null;
    }
}
