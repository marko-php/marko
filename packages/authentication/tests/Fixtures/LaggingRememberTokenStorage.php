<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Fixtures;

use Marko\Authentication\Token\RememberTokenRecord;
use Psr\Clock\ClockInterface;

/**
 * In-memory remember tokens whose selector lookup misses unless it runs inside the primary read scope, like a
 * replica that has not yet received a just-issued token.
 */
class LaggingRememberTokenStorage extends InMemoryRememberTokenStorage
{
    public function __construct(
        ClockInterface $clock,
        private readonly RecordingPrimaryReadScope $scope,
    ) {
        parent::__construct($clock);
    }

    public function findBySelector(
        string $guard,
        string $selector,
    ): ?RememberTokenRecord {
        if (!$this->scope->onPrimary) {
            return null;
        }

        return parent::findBySelector($guard, $selector);
    }
}
