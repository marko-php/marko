<?php

declare(strict_types=1);

namespace Marko\Session\Database\Handler;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\PrimaryReadInterface;
use Marko\Session\Config\SessionConfig;
use Marko\Session\Contracts\SessionHandlerInterface;
use Marko\Session\SessionIdGenerator;
use Psr\Clock\ClockInterface;
use Random\RandomException;

readonly class DatabaseSessionHandler implements SessionHandlerInterface
{
    private const string TABLE = 'sessions';

    public function __construct(
        private ConnectionInterface $connection,
        private SessionConfig $config,
        private ClockInterface $clock,
        private SessionIdGenerator $sessionIdGenerator,
    ) {}

    /**
     * The sessions table name quoted for the connection's SQL dialect.
     */
    private function table(): string
    {
        return $this->connection->quoteIdentifier(self::TABLE);
    }

    /**
     * Run a session read against the primary database.
     *
     * Logout and ID regeneration delete the old row on the primary. Reading
     * it back from a lagging replica would let a replayed old cookie pass
     * validateId() and read() its authenticated payload, so a connection that
     * can route reads elsewhere is told to use the primary.
     *
     * @param array<mixed> $bindings
     * @return array<array<string, mixed>>
     */
    private function queryPrimary(
        string $sql,
        array $bindings,
    ): array {
        if ($this->connection instanceof PrimaryReadInterface) {
            return $this->connection->onPrimary(
                fn (): array => $this->connection->query($sql, $bindings),
            );
        }

        return $this->connection->query($sql, $bindings);
    }

    public function open(
        string $path,
        string $name,
    ): bool {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(
        string $id,
    ): string|false {
        $results = $this->queryPrimary(
            "SELECT payload FROM {$this->table()} WHERE id = ?",
            [$id],
        );

        if ($results === []) {
            return '';
        }

        return $results[0]['payload'];
    }

    public function write(
        string $id,
        string $data,
    ): bool {
        $now = $this->clock->now()->getTimestamp();

        if ($this->connection->driverName() === 'mysql') {
            $this->connection->execute(
                "INSERT INTO {$this->table()} (id, payload, last_activity) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE payload = VALUES(payload), last_activity = VALUES(last_activity)",
                [$id, $data, $now],
            );
        } else {
            $this->connection->execute(
                "INSERT INTO {$this->table()} (id, payload, last_activity) VALUES (?, ?, ?) ON CONFLICT (id) DO UPDATE SET payload = excluded.payload, last_activity = excluded.last_activity",
                [$id, $data, $now],
            );
        }

        return true;
    }

    public function destroy(
        string $id,
    ): bool {
        $this->connection->execute(
            "DELETE FROM {$this->table()} WHERE id = ?",
            [$id],
        );

        return true;
    }

    public function gc(
        int $max_lifetime,
    ): int|false {
        $expireTime = $this->clock->now()->getTimestamp() - $max_lifetime;

        return $this->connection->execute(
            "DELETE FROM {$this->table()} WHERE last_activity < ?",
            [$expireTime],
        );
    }

    /**
     * Create a new session id with the shared session id generator.
     *
     * @throws RandomException
     */
    public function create_sid(): string
    {
        return $this->sessionIdGenerator->generate();
    }

    /**
     * A session is known when its row exists and its last activity falls
     * within the configured lifetime, measured with the injected clock.
     * Expired rows are left for gc() to delete.
     *
     * @throws InvalidDurationException
     */
    public function validateId(
        string $id,
    ): bool {
        $activeSince = $this->clock->now()->getTimestamp() - Durations::toSeconds($this->config->lifetime);

        return $this->queryPrimary(
            "SELECT 1 FROM {$this->table()} WHERE id = ? AND last_activity >= ?",
            [$id, $activeSince],
        ) !== [];
    }

    /**
     * Replace the payload of a session whose row still exists. Never inserts.
     *
     * MySQL reports 0 affected rows when the row already holds these values,
     * so only a missing row counts as a session that is gone.
     */
    public function update(
        string $id,
        string $data,
    ): bool {
        $affected = $this->connection->execute(
            "UPDATE {$this->table()} SET payload = ?, last_activity = ? WHERE id = ?",
            [$data, $this->clock->now()->getTimestamp(), $id],
        );

        if ($affected > 0) {
            return true;
        }

        return $this->queryPrimary(
            "SELECT 1 FROM {$this->table()} WHERE id = ?",
            [$id],
        ) !== [];
    }

    /**
     * Slide the expiry of an existing session forward without rewriting its
     * payload. Never inserts: an id with no row stays without one.
     */
    public function updateTimestamp(
        string $id,
        string $data,
    ): bool {
        $this->connection->execute(
            "UPDATE {$this->table()} SET last_activity = ? WHERE id = ?",
            [$this->clock->now()->getTimestamp(), $id],
        );

        return true;
    }
}
