<?php

declare(strict_types=1);

namespace Marko\Authentication\Database\Repository;

use DateMalformedStringException;
use DateTimeImmutable;
use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Contracts\PasswordResetTokenRepositoryInterface;
use Marko\Authentication\PasswordReset\PasswordResetTokenRecord;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\PrimaryReadInterface;
use Marko\Database\Query\QueryBuilderFactoryInterface;

/**
 * Keeps password reset token hashes in the password_reset_tokens table, one row per user of the reset provider.
 *
 * Rows are keyed by authentication.password_reset.provider and the user's auth identifier, so a token issued for
 * user 7 of one provider never matches user 7 of another. Unlike the cache default, rows outlive cache flushes,
 * and expired ones stay until deleteExpired() (run by `marko auth:clear-reset-tokens`) removes them.
 */
class DatabasePasswordResetTokenRepository implements PasswordResetTokenRepositoryInterface
{
    private const string TABLE = 'password_reset_tokens';

    public function __construct(
        private ConnectionInterface $connection,
        private QueryBuilderFactoryInterface $queryBuilderFactory,
        private AuthConfig $authConfig,
        private DatabaseTimezoneConfig $databaseTimezoneConfig,
    ) {}

    /**
     * An upsert on (provider, user_id), so two reset requests racing for one user leave a single row.
     *
     * @throws ConfigNotFoundException
     */
    public function store(
        int|string $userId,
        string $tokenHash,
        DateTimeImmutable $createdAt,
    ): void {
        $this->queryBuilderFactory->create()
            ->table(self::TABLE)
            ->upsert(
                [[
                    'provider' => $this->authConfig->passwordResetProvider(),
                    'user_id' => (string) $userId,
                    'token_hash' => $tokenHash,
                    'created_at' => $this->databaseTimezoneConfig->format($createdAt),
                ]],
                ['provider', 'user_id'],
                ['token_hash', 'created_at'],
            );
    }

    /**
     * Reads on the primary when the connection can route reads to a replica, because a token that was just used
     * or replaced must not still be found on a lagging replica.
     *
     * @throws DateMalformedStringException|ConfigNotFoundException
     */
    public function find(
        int|string $userId,
    ): ?PasswordResetTokenRecord {
        $sql = sprintf(
            'SELECT %s, %s FROM %s WHERE %s = ? AND %s = ?',
            $this->column('token_hash'),
            $this->column('created_at'),
            $this->table(),
            $this->column('provider'),
            $this->column('user_id'),
        );
        $bindings = [$this->authConfig->passwordResetProvider(), (string) $userId];
        $rows = $this->connection instanceof PrimaryReadInterface
            ? $this->connection->onPrimary(fn (): array => $this->connection->query($sql, $bindings))
            : $this->connection->query($sql, $bindings);

        if ($rows === []) {
            return null;
        }

        return new PasswordResetTokenRecord(
            tokenHash: (string) $rows[0]['token_hash'],
            createdAt: $this->databaseTimezoneConfig->parse((string) $rows[0]['created_at']),
        );
    }

    /**
     * Reads the row on the primary, then deletes it only when the hash still matches, so of two requests
     * redeeming one token exactly one sees a single deleted row.
     *
     * @throws DateMalformedStringException|ConfigNotFoundException
     */
    public function consume(
        int|string $userId,
        string $tokenHash,
    ): ?PasswordResetTokenRecord {
        $record = $this->find($userId);

        if (!$record instanceof PasswordResetTokenRecord) {
            return null;
        }

        $deleted = $this->connection->execute(
            sprintf(
                'DELETE FROM %s WHERE %s = ? AND %s = ? AND %s = ?',
                $this->table(),
                $this->column('provider'),
                $this->column('user_id'),
                $this->column('token_hash'),
            ),
            [$this->authConfig->passwordResetProvider(), (string) $userId, $tokenHash],
        );

        return $deleted === 1 ? $record : null;
    }

    /**
     * @throws ConfigNotFoundException
     */
    public function delete(
        int|string $userId,
    ): void {
        $this->connection->execute(
            sprintf(
                'DELETE FROM %s WHERE %s = ? AND %s = ?',
                $this->table(),
                $this->column('provider'),
                $this->column('user_id'),
            ),
            [$this->authConfig->passwordResetProvider(), (string) $userId],
        );
    }

    /**
     * Deletes expired tokens of every provider, so tokens left behind by a provider the app no longer resets
     * passwords for are cleared too.
     */
    public function deleteExpired(
        DateTimeImmutable $before,
    ): int {
        return $this->connection->execute(
            sprintf('DELETE FROM %s WHERE %s < ?', $this->table(), $this->column('created_at')),
            [$this->databaseTimezoneConfig->format($before)],
        );
    }

    private function table(): string
    {
        return $this->connection->quoteIdentifier(self::TABLE);
    }

    private function column(
        string $name,
    ): string {
        return $this->connection->quoteIdentifier($name);
    }
}
