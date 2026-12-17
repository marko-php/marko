<?php

declare(strict_types=1);

use Marko\Database\Connection\ConnectionInterface;
use Marko\Testing\Database\TestDatabase;

use function Marko\Testing\Tests\withEnvVariables;

/*
 * The cases WorkerDatabasePgSqlTest and WorkerDatabaseMySqlTest run against their own server (#858): every
 * parallel test token gets its own database, created and migrated when TestDatabase boots. They live here so
 * both files prove the same thing.
 *
 * The tests must not depend on the token of their own process: CI runs the group serially, so none is set there,
 * and locally paratest sets one. The configured database name and the projects are therefore built before a token
 * is set, with literal values in config/database.php, and TEST_TOKEN and APP_ENV are only set around each boot.
 */

/**
 * Two tokens, so a case can show that one worker does not see the rows of the other.
 */
const WORKER_DATABASE_TOKENS = ['wdbone', 'wdbtwo'];

/**
 * What the cases need from a server, so a driver that is not a server (a file) can stand in.
 *
 * @param array<string, int|string> $server Connection settings of a user who may create databases
 * @return array{exists: Closure(string): bool, drop: Closure(string): void, current: Closure(ConnectionInterface): string}
 */
function workerDatabaseServerOperations(
    array $server,
): array {
    $isPgSql = $server['driver'] === 'pgsql';
    $admin = fn (): PDO => new PDO(
        $isPgSql
            ? sprintf('pgsql:host=%s;port=%d;dbname=postgres', $server['host'], $server['port'])
            : sprintf('mysql:host=%s;port=%d', $server['host'], $server['port']),
        (string) $server['username'],
        (string) $server['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );

    return [
        'exists' => function (string $database) use ($admin, $isPgSql): bool {
            $statement = $admin()->prepare(
                $isPgSql
                    ? 'SELECT 1 FROM pg_database WHERE datname = ?'
                    : 'SELECT 1 FROM information_schema.schemata WHERE schema_name = ?',
            );
            $statement->execute([$database]);

            return $statement->fetchColumn() !== false;
        },
        // The names are made of letters, digits and underscores, so quoting them by hand is safe here.
        'drop' => function (string $database) use ($admin, $isPgSql): void {
            $admin()->exec(
                $isPgSql
                    ? "DROP DATABASE IF EXISTS \"$database\" WITH (FORCE)"
                    : "DROP DATABASE IF EXISTS `$database`",
            );
        },
        'current' => fn (ConnectionInterface $connection): string => $connection->query(
            $isPgSql
                ? 'SELECT current_database() AS name'
                : 'SELECT DATABASE() AS name',
        )[0]['name'],
    ];
}

/**
 * A project with one driver, a `widgets` migration that every server accepts, and a config/database.php with
 * the literal connection settings.
 *
 * @param array<string, int|string> $server
 * @throws RuntimeException
 */
function buildWorkerDatabaseProject(
    array $server,
): string {
    $project = createIntegrationProject(['clock', 'config', 'core', 'database', 'database-' . $server['driver']]);

    makeIntegrationDirectory("$project/config");
    makeIntegrationDirectory("$project/database/migrations");
    file_put_contents(
        "$project/config/database.php",
        "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($server, true) . ";\n",
    );
    file_put_contents("$project/database/migrations/2026_01_01_000001_create_widgets_table.php", <<<'PHP'
        <?php

        declare(strict_types=1);

        use Marko\Database\Connection\ConnectionInterface;
        use Marko\Database\Migration\Migration;

        return new class () extends Migration
        {
            public function up(
                ConnectionInterface $connection,
            ): void {
                $this->execute($connection, 'CREATE TABLE widgets (id INTEGER PRIMARY KEY)');
            }

            public function down(
                ConnectionInterface $connection,
            ): void {
                $this->execute($connection, 'DROP TABLE IF EXISTS widgets');
            }
        };
        PHP);

    return $project;
}

/**
 * The ids in the widgets table of a worker's database.
 *
 * @return list<int>
 */
function workerDatabaseWidgetIds(
    TestDatabase $database,
): array {
    return array_map(
        fn (mixed $id): int => (int) $id,
        array_column($database->connection()->query('SELECT id FROM widgets ORDER BY id'), 'id'),
    );
}

/**
 * Boot a project with each token and show that every token got its own database, created and migrated, and
 * that rows written with one token are not visible with the other. The databases a token would use are named
 * `<configured name>_test_<token>`; they are dropped before the boots (a run that was cut short leaves them
 * behind) and after, once the connections are closed. The configured database itself must never be created.
 *
 * @param array<string, int|string> $server Settings of a server user who may create databases; 'database' is the configured name
 * @param array{exists: Closure(string): bool, drop: Closure(string): void, current: Closure(ConnectionInterface): string} $operations
 * @throws Throwable
 */
function assertWorkerDatabases(
    array $server,
    array $operations,
): void {
    $names = [];

    foreach (WORKER_DATABASE_TOKENS as $token) {
        $names[$token] = $server['database'] . '_test_' . $token;
    }

    $projects = [];
    $databases = [];

    try {
        foreach ($names as $token => $name) {
            $operations['drop']($name);
            $projects[$token] = buildWorkerDatabaseProject($server);
        }

        [$one, $two] = WORKER_DATABASE_TOKENS;

        foreach (WORKER_DATABASE_TOKENS as $token) {
            $databases[$token] = withEnvVariables(
                ['APP_ENV' => 'testing', 'MARKO_ENV' => null, 'TEST_TOKEN' => $token],
                fn (): TestDatabase => TestDatabase::boot($projects[$token]),
            );
        }

        expect($operations['exists']($names[$one]))->toBeTrue()
            ->and($operations['exists']($names[$two]))->toBeTrue()
            ->and($operations['exists']((string) $server['database']))->toBeFalse()
            ->and($operations['current']($databases[$one]->connection()))->toBe($names[$one])
            ->and($operations['current']($databases[$two]->connection()))->toBe($names[$two])
            ->and($databases[$one]->appliedMigrations())->toHaveCount(1)
            ->and($databases[$two]->appliedMigrations())->toHaveCount(1)
            ->and(workerDatabaseWidgetIds($databases[$one]))->toBeEmpty()
            ->and(workerDatabaseWidgetIds($databases[$two]))->toBeEmpty();

        $databases[$one]->connection()->execute('INSERT INTO widgets (id) VALUES (1)');

        expect(workerDatabaseWidgetIds($databases[$one]))->toBe([1])
            ->and(workerDatabaseWidgetIds($databases[$two]))->toBeEmpty();

        $databases[$two]->connection()->execute('INSERT INTO widgets (id) VALUES (2)');

        expect(workerDatabaseWidgetIds($databases[$one]))->toBe([1])
            ->and(workerDatabaseWidgetIds($databases[$two]))->toBe([2]);
    } finally {
        foreach ($databases as $database) {
            $database->connection()->disconnect();
        }

        foreach ($names as $name) {
            $operations['drop']($name);
        }

        foreach ($projects as $project) {
            removeIntegrationProject($project);
        }
    }
}
