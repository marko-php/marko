<?php

declare(strict_types=1);

namespace Marko\Authentication\Database\Tests\Fixtures;

use DateMalformedStringException;
use DateTimeImmutable;
use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\Database\Connection\ConnectionInterface;
use SensitiveParameter;

/**
 * Reads users from a users table through the connection's query(), so a replica connection answers from
 * whichever database the read is routed to.
 */
readonly class ConnectionUserProvider implements UserProviderInterface
{
    public function __construct(
        private ConnectionInterface $connection,
    ) {}

    /**
     * @throws DateMalformedStringException
     */
    public function retrieveById(
        int|string $identifier,
    ): ?AuthenticatableInterface {
        return $this->firstUser('SELECT * FROM users WHERE id = ?', [$identifier]);
    }

    public function retrieveByCredentials(
        #[SensitiveParameter] array $credentials,
    ): ?AuthenticatableInterface {
        return $this->firstUser('SELECT * FROM users WHERE email = ?', [$credentials['email']]);
    }

    public function validateCredentials(
        AuthenticatableInterface $user,
        #[SensitiveParameter] array $credentials,
    ): bool {
        return password_verify($credentials['password'], $user->getAuthPassword());
    }

    public function rehashPasswordIfNeeded(
        AuthenticatableInterface $user,
        #[SensitiveParameter] array $credentials,
    ): void {}

    /**
     * @throws DateMalformedStringException
     */
    public function retrieveByRememberToken(
        int|string $identifier,
        string $token,
    ): ?AuthenticatableInterface {
        return $this->firstUser(
            'SELECT * FROM users WHERE id = ? AND remember_token = ?',
            [$identifier, $token],
        );
    }

    public function updateRememberToken(
        AuthenticatableInterface $user,
        ?string $token,
        ?DateTimeImmutable $expiresAt,
    ): void {
        $user->setRememberToken($token);
        $user->setRememberTokenExpiresAt($expiresAt);
        $this->connection->execute(
            'UPDATE users SET remember_token = ?, remember_token_expires_at = ? WHERE id = ?',
            [$token, $expiresAt?->format('Y-m-d H:i:s'), $user->getAuthIdentifier()],
        );
    }

    /**
     * @param list<int|string> $bindings
     * @throws DateMalformedStringException
     */
    private function firstUser(
        string $sql,
        array $bindings,
    ): ?SessionVersionUser {
        $row = $this->connection->query($sql, $bindings)[0] ?? null;

        if ($row === null) {
            return null;
        }

        return new SessionVersionUser(
            id: $row['id'],
            sessionVersion: $row['session_version'],
            password: $row['password'] ?? 'hashed-password',
            rememberToken: $row['remember_token'],
            rememberTokenExpiresAt: $row['remember_token_expires_at'] === null
                ? null
                : new DateTimeImmutable($row['remember_token_expires_at']),
        );
    }
}
