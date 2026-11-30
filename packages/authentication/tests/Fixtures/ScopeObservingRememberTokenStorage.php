<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Fixtures;

use Marko\Authentication\Token\RememberTokenRecord;
use Psr\Clock\ClockInterface;

/**
 * In-memory remember tokens that record whether each call ran inside the primary read scope.
 */
class ScopeObservingRememberTokenStorage extends InMemoryRememberTokenStorage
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
        $this->scope->observe('findBySelector');

        return parent::findBySelector($guard, $selector);
    }

    public function rotateValidator(
        string $guard,
        string $selector,
        string $currentValidatorHash,
        string $newValidatorHash,
    ): bool {
        $this->scope->observe('rotateValidator');

        return parent::rotateValidator($guard, $selector, $currentValidatorHash, $newValidatorHash);
    }
}
