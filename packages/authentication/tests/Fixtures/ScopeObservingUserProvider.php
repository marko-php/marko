<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Fixtures;

use Marko\Authentication\AuthenticatableInterface;
use Marko\Testing\Fake\FakeUserProvider;

/**
 * A FakeUserProvider that records whether each read ran inside the primary read scope.
 */
class ScopeObservingUserProvider extends FakeUserProvider
{
    /**
     * @param array<int|string, AuthenticatableInterface> $users keyed by identifier
     */
    public function __construct(
        private readonly RecordingPrimaryReadScope $scope,
        array $users = [],
    ) {
        parent::__construct($users);
    }

    public function retrieveById(
        int|string $identifier,
    ): ?AuthenticatableInterface {
        $this->scope->observe('retrieveById');

        return parent::retrieveById($identifier);
    }

    public function retrieveByRememberToken(
        int|string $identifier,
        string $token,
    ): ?AuthenticatableInterface {
        $this->scope->observe('retrieveByRememberToken');

        return parent::retrieveByRememberToken($identifier, $token);
    }
}
