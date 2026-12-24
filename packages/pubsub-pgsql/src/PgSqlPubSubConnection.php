<?php

declare(strict_types=1);

namespace Marko\PubSub\PgSql;

use function Amp\Postgres\connect;

use Amp\Postgres\PostgresConfig;

use Amp\Postgres\PostgresConnection;
use Amp\Sql\SqlConnectionException;
use Amp\Sql\SqlException;
use Marko\Core\Support\ErrorCapture;
use Marko\PubSub\Exceptions\PubSubException;
use PgSql\Connection;
use SensitiveParameter;

class PgSqlPubSubConnection
{
    /**
     * The libpq sslmode values. Only verify-full both encrypts and checks that the server certificate
     * belongs to the host; prefer (libpq's default when unset) falls back to plain text silently.
     */
    public const array SSL_MODES = ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'];

    private ?PostgresConnection $connection = null;

    /**
     * @throws PubSubException
     */
    public function __construct(
        public readonly string $host = '127.0.0.1',
        public readonly int $port = 5432,
        public readonly ?string $user = null,
        #[SensitiveParameter] public readonly ?string $password = null,
        public readonly ?string $database = null,
        public readonly string $prefix = 'marko_',
        public readonly ?string $sslMode = null,
    ) {
        if (
            $sslMode !== null
            && !in_array($sslMode, self::SSL_MODES, true)
        ) {
            throw PubSubException::invalidConnectionOption(
                configKey: 'pubsub-pgsql.sslmode',
                value: $sslMode,
                validValues: self::SSL_MODES,
            );
        }
    }

    /**
     * @throws PubSubException|SqlException
     */
    public function connection(): PostgresConnection
    {
        if ($this->connection === null) {
            try {
                $this->connection = $this->createConnection();
            } catch (SqlConnectionException $exception) {
                throw PubSubException::connectionFailed(
                    driver: 'pgsql',
                    reason: "$this->host:$this->port: {$exception->getMessage()}",
                    previous: $exception,
                );
            }
        }

        return $this->connection;
    }

    public function disconnect(): void
    {
        $this->connection = null;
    }

    public function isConnected(): bool
    {
        return $this->connection !== null;
    }

    protected function createConfig(): PostgresConfig
    {
        return new PostgresConfig(
            $this->host,
            $this->port,
            $this->user,
            $this->password,
            $this->database,
            sslMode: $this->sslMode,
        );
    }

    /**
     * @throws SqlException
     */
    protected function createConnection(): PostgresConnection
    {
        $this->assertServerAccepts();

        return connect($this->createConfig());
    }

    /**
     * Connects once and blocking before amphp does, so a refused connect never reaches the event loop.
     *
     * A newer libpq closes its socket on a refused connect while amphp still watches it. amphp disables
     * one watcher, and Revolt's poll driver then fails to change the other on a closed descriptor. This
     * happens with libpq 17.12 (Linux) and 19.0 (macOS), not with 15.20. The event loop throws it into
     * the main program, where no catch around the connect can reach it (a fiber included). Finding the
     * failure here keeps it out of the event loop. The check blocks: up to connect_timeout seconds for
     * each address when the server does not answer. It runs once for each connection, not for each
     * publish or subscribe. Remove this method when Revolt or amphp fixes the watcher handling.
     *
     * @throws SqlConnectionException
     */
    protected function assertServerAccepts(): void
    {
        if (!extension_loaded('pgsql')) {
            return;
        }

        $connectionString = $this->createConfig()->getConnectionString() . ' connect_timeout=2';
        $probe = ErrorCapture::run(
            $reason,
            static fn (): Connection|false => pg_connect($connectionString, PGSQL_CONNECT_FORCE_NEW),
        );

        if ($probe === false) {
            throw new SqlConnectionException($reason ?? 'pg_connect() failed');
        }

        pg_close($probe);
    }
}
