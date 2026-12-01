<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Fixtures;

use Marko\Authentication\AuthenticatableInterface;
use Marko\Testing\Fake\FakeUserProvider;
use SensitiveParameter;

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

    public function retrieveByCredentials(
        #[SensitiveParameter] array $credentials,
    ): ?AuthenticatableInterface {
        $this->scope->observe('retrieveByCredentials');

        return parent::retrieveByCredentials($credentials);
    }

    public function validateCredentials(
        AuthenticatableInterface $user,
        #[SensitiveParameter] array $credentials,
    ): bool {
        $this->scope->observe('validateCredentials');

        return parent::validateCredentials($user, $credentials);
    }

    public function rehashPasswordIfNeeded(
        AuthenticatableInterface $user,
        #[SensitiveParameter] array $credentials,
    ): void {
        $this->scope->observe('rehashPasswordIfNeeded');

        parent::rehashPasswordIfNeeded($user, $credentials);
    }
}
