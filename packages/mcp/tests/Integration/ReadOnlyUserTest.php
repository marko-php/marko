<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Path\ProjectPaths;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Connection\ConnectionFactoryInterface;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\MySql\Connection\MySqlConnection;
use Marko\Database\MySql\Connection\MySqlConnectionFactory;
use Marko\Database\MySql\Tests\Fixtures\IntegrationDatabase as MySqlIntegrationDatabase;
use Marko\Database\PgSql\Connection\PgSqlConnection;
use Marko\Database\PgSql\Connection\PgSqlConnectionFactory;
use Marko\Database\PgSql\Tests\Fixtures\IntegrationDatabase as PgSqlIntegrationDatabase;
use Marko\Mcp\Tools\Runtime\Adapters\MarkoQueryConnection;
use Marko\Mcp\Tools\Runtime\Adapters\QueryConnectionFactory;
use Marko\Mcp\Tools\Runtime\QueryDatabaseTool;
use Marko\Testing\Fake\FakeConfigRepository;

/*
 * query_database on a least-privilege database user (#760): the user is created on a real PostgreSQL or MySQL
 * server, handed to the tool through QueryConnectionFactory (the mcp.database.connection path), and the database
 * itself must refuse a write even with writes enabled. Admin settings come from the database-pgsql and
 * database-mysql IntegrationDatabase fixtures (MARKO_TEST_PGSQL_* / MARKO_TEST_MYSQL_*); each case skips without
 * its host and fails instead with MARKO_INTEGRATION_REQUIRED set. Roles and users are server-global, so the fixed
 * probe names are dropped before they are created and again after every case.
 */

pest()->group('integration-services');

const READ_ONLY_USER = 'marko_mcp_readonly_probe';
const READ_ONLY_PASSWORD = 'marko-mcp-readonly-probe-pw';
const READ_ONLY_TABLE = 'mcp_read_only_user_probe';

/**
 * Drops the probe role or user, as the admin connection. Idempotent.
 */
function dropReadOnlyUser(
    string $driver,
    ConnectionInterface $admin,
): void {
    if ($driver === 'mysql') {
        $admin->execute("DROP USER IF EXISTS '" . READ_ONLY_USER . "'@'%'");

        return;
    }

    $exists = $admin->query('SELECT 1 AS found FROM pg_roles WHERE rolname = ?', [READ_ONLY_USER]) !== [];

    if ($exists) {
        $admin->execute('DROP OWNED BY ' . READ_ONLY_USER);
        $admin->execute('DROP ROLE ' . READ_ONLY_USER);
    }
}

/**
 * Creates the probe user with SELECT on the probe table only.
 */
function createReadOnlyUser(
    string $driver,
    ConnectionInterface $admin,
    DatabaseConfig $config,
): void {
    if ($driver === 'mysql') {
        $admin->execute("CREATE USER '" . READ_ONLY_USER . "'@'%' IDENTIFIED BY '" . READ_ONLY_PASSWORD . "'");
        $admin->execute(
            "GRANT SELECT ON $config->database." . READ_ONLY_TABLE . " TO '" . READ_ONLY_USER . "'@'%'",
        );

        return;
    }

    $admin->execute('CREATE ROLE ' . READ_ONLY_USER . " LOGIN PASSWORD '" . READ_ONLY_PASSWORD . "'");
    $admin->execute("GRANT CONNECT ON DATABASE $config->database TO " . READ_ONLY_USER);
    $admin->execute('GRANT USAGE ON SCHEMA public TO ' . READ_ONLY_USER);
    $admin->execute('GRANT SELECT ON ' . READ_ONLY_TABLE . ' TO ' . READ_ONLY_USER);
}

/**
 * The admin connection and a query_database handler on the least-privilege user, built through
 * QueryConnectionFactory from connection settings, or a skip reason.
 *
 * @return array{admin: ?ConnectionInterface, restricted: ?ConnectionInterface, tool: ?QueryDatabaseTool, skipReason: ?string}
 */
function readOnlyUserSetup(
    string $driver,
): array {
    if ($driver === 'pgsql') {
        $config = PgSqlIntegrationDatabase::config();
        $skipReason = PgSqlIntegrationDatabase::SKIP_REASON;
        $admin = $config === null ? null : new PgSqlConnection($config);
        $driverFactory = new PgSqlConnectionFactory(new Container());
    } else {
        $config = MySqlIntegrationDatabase::config();
        $skipReason = MySqlIntegrationDatabase::SKIP_REASON;
        $admin = $config === null ? null : new MySqlConnection($config);
        $driverFactory = new MySqlConnectionFactory(new Container());
    }

    if (
        $config === null
        || $admin === null
    ) {
        return ['admin' => null, 'restricted' => null, 'tool' => null, 'skipReason' => $skipReason];
    }

    $admin->execute('DROP TABLE IF EXISTS ' . READ_ONLY_TABLE);
    $admin->execute('CREATE TABLE ' . READ_ONLY_TABLE . ' (id INT PRIMARY KEY, name VARCHAR(50))');
    $admin->execute('INSERT INTO ' . READ_ONLY_TABLE . " (id, name) VALUES (1, 'Alice')");

    dropReadOnlyUser($driver, $admin);
    createReadOnlyUser($driver, $admin, $config);

    $connection = readOnlyUserConnection($driverFactory, $config, $driver);

    return [
        'admin' => $admin,
        'restricted' => $connection,
        'tool' => QueryDatabaseTool::definition(new MarkoQueryConnection($connection), writesEnabled: true)->handler,
        'skipReason' => null,
    ];
}

function readOnlyUserConnection(
    ConnectionFactoryInterface $driverFactory,
    DatabaseConfig $admin,
    string $driver,
): ConnectionInterface {
    $factory = new QueryConnectionFactory(
        $driverFactory,
        new FakeConfigRepository(),
        new ProjectPaths(sys_get_temp_dir()),
    );

    return $factory->make([
        'driver' => $driver,
        'host' => $admin->host,
        'port' => $admin->port,
        'database' => $admin->database,
        'username' => READ_ONLY_USER,
        'password' => READ_ONLY_PASSWORD,
    ]);
}

function readOnlyUserRowCount(
    ConnectionInterface $admin,
): int {
    return (int) $admin->query('SELECT COUNT(*) AS total FROM ' . READ_ONLY_TABLE)[0]['total'];
}

beforeEach(function (): void {
    unset($this->admin, $this->restricted, $this->driver);
});

afterEach(function (): void {
    if (isset($this->admin)) {
        // The role cannot be dropped cleanly while it still has a session.
        $this->restricted->disconnect();
        dropReadOnlyUser($this->driver, $this->admin);
        $this->admin->execute('DROP TABLE IF EXISTS ' . READ_ONLY_TABLE);
        $this->admin->disconnect();
    }
});

/**
 * Sets up the case or skips it, and records what afterEach cleans up.
 */
function readOnlyUserCase(
    object $case,
    string $driver,
): QueryDatabaseTool {
    ['admin' => $admin, 'restricted' => $restricted, 'tool' => $tool, 'skipReason' => $skipReason] = readOnlyUserSetup(
        $driver,
    );

    if ($admin === null) {
        $case->markTestSkipped((string) $skipReason);
    }

    $case->admin = $admin;
    $case->restricted = $restricted;
    $case->driver = $driver;

    return $tool;
}

it('reads through query_database on a least-privilege pgsql user set in mcp.database.connection', function (): void {
    $tool = readOnlyUserCase($this, 'pgsql');

    $result = $tool->handle(['sql' => 'SELECT id, name FROM ' . READ_ONLY_TABLE]);

    expect($result)->not->toHaveKey('isError')
        ->and($result['content'][0]['text'])->toContain('Alice');
})->issue(760);

it(
    'has the database refuse a query_database write on a least-privilege pgsql user even with writes enabled',
    function (): void {
        $tool = readOnlyUserCase($this, 'pgsql');

        $result = $tool->handle(['sql' => 'DELETE FROM ' . READ_ONLY_TABLE, 'allowWrite' => true, 'confirm' => true]);

        expect($result['isError'])->toBeTrue()
            ->and($result['content'][0]['text'])->toStartWith('ERROR:')
            ->toMatch('/permission denied/i')
            ->and(readOnlyUserRowCount($this->admin))->toBe(1);
    },
)->issue(760);

it('reads through query_database on a least-privilege mysql user set in mcp.database.connection', function (): void {
    $tool = readOnlyUserCase($this, 'mysql');

    $result = $tool->handle(['sql' => 'SELECT id, name FROM ' . READ_ONLY_TABLE]);

    expect($result)->not->toHaveKey('isError')
        ->and($result['content'][0]['text'])->toContain('Alice');
})->issue(760);

it(
    'has the database refuse a query_database write on a least-privilege mysql user even with writes enabled',
    function (): void {
        $tool = readOnlyUserCase($this, 'mysql');

        $result = $tool->handle(['sql' => 'DELETE FROM ' . READ_ONLY_TABLE, 'allowWrite' => true, 'confirm' => true]);

        expect($result['isError'])->toBeTrue()
            ->and($result['content'][0]['text'])->toStartWith('ERROR:')
            ->toMatch('/denied/i')
            ->and(readOnlyUserRowCount($this->admin))->toBe(1);
    },
)->issue(760);
