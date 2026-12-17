<?php

declare(strict_types=1);

namespace Marko\Testing\Tests;

use Closure;
use PDO;
use RuntimeException;

/**
 * The fixture project the TestClient tests boot: routes for JSON, forms,
 * redirects, cookies, sessions, auth and request-scoped state.
 */
function httpAppPath(): string
{
    return __DIR__ . '/fixtures/http-app';
}

/**
 * Remove the session files the fixture app wrote for this process (see the
 * fixture's config/session.php).
 */
function removeHttpAppSessions(): void
{
    removeTree(sys_get_temp_dir() . '/marko-testing-http-app/' . getmypid());
}

/**
 * The fixture project whose boot installs global handlers: the real
 * marko/errors-simple module wiring registers an error handler and an
 * exception handler from its boot callback.
 */
function errorsAppPath(): string
{
    return __DIR__ . '/fixtures/errors-app';
}

/**
 * PHP's error and exception handler stacks, bottom first, read without
 * changing them (PHP has no getter, so each handler is popped and pushed back).
 *
 * @return array{errorHandlers: list<mixed>, exceptionHandlers: list<mixed>}
 */
function globalHandlerStacks(): array
{
    $read = static function (Closure $set, Closure $restore): array {
        $handlers = [];

        while (($handler = $set(null)) !== null) {
            $restore();
            $handlers[] = $handler;
            $restore();
        }

        $restore();
        $handlers = array_reverse($handlers);

        foreach ($handlers as $handler) {
            $set($handler);
        }

        return $handlers;
    };

    return [
        'errorHandlers' => $read(set_error_handler(...), restore_error_handler(...)),
        'exceptionHandlers' => $read(set_exception_handler(...), restore_exception_handler(...)),
    ];
}

/**
 * The fixture project the TestDatabase tests boot: an app module that binds
 * an in-memory recording connection the way a driver package would.
 */
function databaseAppPath(): string
{
    return __DIR__ . '/fixtures/database-app';
}

/**
 * Run $callback with APP_ENV set to $name (MARKO_ENV cleared; null leaves
 * both unset), restoring both afterwards. AppEnvironment reads the
 * variables on every call.
 *
 * @template T
 * @param Closure(): T $callback
 * @return T
 */
function withAppEnv(
    ?string $name,
    Closure $callback,
): mixed {
    return withEnvVariables(['APP_ENV' => $name, 'MARKO_ENV' => null], $callback);
}

/**
 * The fixture project with the real encryption and routing config defaults, which
 * leave the encryption key and the URL signing key empty until the environment sets them.
 */
function keysAppPath(): string
{
    return __DIR__ . '/fixtures/keys-app';
}

/**
 * Run $callback with the given environment variables (null unsets one), restoring
 * them afterwards. Env reads $_ENV first, then getenv().
 *
 * @template T
 * @param array<string, ?string> $variables
 * @param Closure(): T $callback
 * @return T
 */
function withEnvVariables(
    array $variables,
    Closure $callback,
): mixed {
    $saved = [];

    foreach ($variables as $name => $value) {
        $saved[$name] = [
            'env' => array_key_exists($name, $_ENV) ? $_ENV[$name] : null,
            'process' => getenv($name),
        ];
        setEnvVariable($name, $value);
    }

    try {
        return $callback();
    } finally {
        foreach ($saved as $name => $values) {
            unset($_ENV[$name]);
            putenv($name);

            if ($values['env'] !== null) {
                $_ENV[$name] = $values['env'];
            }

            if ($values['process'] !== false) {
                putenv("$name={$values['process']}");
            }
        }
    }
}

/**
 * The fixture project whose module cannot shut down: its shutdown callback needs a
 * service nothing binds, so Application::shutdown() throws.
 */
function failingShutdownAppPath(): string
{
    return __DIR__ . '/fixtures/failing-shutdown-app';
}

/**
 * Run $callback with TEST_TOKEN set to $token (null unsets it), restoring the
 * value afterwards. Under `pest --parallel` every worker has a token.
 *
 * @template T
 * @param Closure(): T $callback
 * @return T
 */
function withTestToken(
    ?string $token,
    Closure $callback,
): mixed {
    return withEnvVariables(['TEST_TOKEN' => $token], $callback);
}

/**
 * Set an environment variable (null unsets it) and return the value it had.
 */
function setEnvVariable(
    string $name,
    ?string $value,
): ?string {
    $previous = getenv($name);

    unset($_ENV[$name]);
    putenv($name);

    if ($value !== null) {
        $_ENV[$name] = $value;
        putenv("$name=$value");
    }

    return $previous === false
        ? null
        : $previous;
}

/**
 * Set TEST_TOKEN (null unsets it) and return the value it had, for a beforeEach()/afterEach() pair
 * in a file whose tests must not see the token of their paratest worker.
 */
function setTestToken(
    ?string $token,
): ?string {
    return setEnvVariable('TEST_TOKEN', $token);
}

/**
 * Set APP_ENV (null unsets it, MARKO_ENV is cleared) and return the value it had, for a
 * beforeAll()/afterAll() pair: a file's beforeEach() is too late for hooks that boot an application.
 */
function setAppEnv(
    ?string $name,
): ?string {
    setEnvVariable('MARKO_ENV', null);

    return setEnvVariable('APP_ENV', $name);
}

/**
 * Run Pest in a subprocess against a fixture Pest project under tests/fixtures, which has its own
 * phpunit.xml and tests/ directory (spec files end in Spec.php, so the monorepo suite never
 * collects them). The child gets the parent environment minus the variables that would make it a
 * worker of the parent's parallel run, plus $environment, and its own result cache.
 *
 * @param string $fixture Directory name below tests/fixtures
 * @param array<string, string> $environment Variables for the child
 * @param list<string> $arguments Further Pest arguments, for example '--parallel'
 * @param ?string $workingDirectory A project the caller built, where the child runs as Pest's root
 *                                  (also for its parallel workers, which start there); null is the
 *                                  monorepo. It needs a vendor/bin/pest that starts the monorepo's
 *                                  Pest with this project's vendor/autoload.php, and a `tests`
 *                                  entry (Pest checks the test directory below its root)
 * @return array{exitCode: int, output: string}
 */
function runFixtureProject(
    string $fixture,
    array $environment = [],
    array $arguments = [],
    ?string $workingDirectory = null,
): array {
    $root = dirname(__DIR__, 3);
    $path = "packages/testing/tests/fixtures/$fixture";
    $configuration = $workingDirectory === null
        ? "$path/phpunit.xml"
        : "$root/$path/phpunit.xml";
    $testDirectory = $workingDirectory === null
        ? "$path/tests"
        : 'tests';
    $cacheDirectory = newTemporaryDirectory();

    $command = [
        PHP_BINARY,
        '-d',
        'memory_limit=2G',
        ($workingDirectory ?? $root) . '/vendor/bin/pest',
        "--configuration=$configuration",
        "--test-directory=$testDirectory",
        '--colors=never',
        "--cache-directory=$cacheDirectory",
        '--do-not-cache-result',
        ...$arguments,
    ];

    $inherited = array_filter(
        getenv(),
        fn (string $value, string $name): bool => !in_array(
            $name,
            ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'],
            true,
        )
            && !str_starts_with($name, 'PEST_PARALLEL'),
        ARRAY_FILTER_USE_BOTH,
    );

    $process = proc_open(
        $command,
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $workingDirectory ?? $root,
        [...$inherited, 'COLLISION_IGNORE_DURATION' => 'true', ...$environment],
    );

    if (!is_resource($process)) {
        throw new RuntimeException("Unable to start the Pest process for the fixture project '$fixture'.");
    }

    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return ['exitCode' => proc_close($process), 'output' => $output];
}

/**
 * The temporary directories the tests of a file built; removed by removeTemporaryDirectories().
 *
 * @param ?string $add A directory to remove later
 * @return list<string>
 */
function temporaryDirectories(
    ?string $add = null,
): array {
    static $directories = [];

    if ($add !== null) {
        $directories[] = $add;
    }

    return $directories;
}

/**
 * A new, empty temporary directory that removeTemporaryDirectories() deletes.
 */
function newTemporaryDirectory(
    bool $removeWithTests = true,
): string {
    $directory = sys_get_temp_dir() . '/marko-testing-' . bin2hex(random_bytes(8));
    mkdir($directory, 0755, true);

    if ($removeWithTests) {
        temporaryDirectories($directory);
    }

    return $directory;
}

/**
 * Delete every directory newTemporaryDirectory() made. A symlink is unlinked, never followed.
 */
function removeTemporaryDirectories(): void
{
    foreach (temporaryDirectories() as $directory) {
        removeTree($directory);
    }
}

function removeTree(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if (
            $item !== '.'
            && $item !== '..'
        ) {
            removeTree("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * A temporary project whose vendor/marko/* link to this monorepo, so the real module.php files
 * run, with the config/database.php that $databaseConfig builds and one migration that creates
 * a `widgets` table. A TestDatabase keeps its application per path, so build one project per
 * token and per test.
 *
 * @param Closure(string): array<string, mixed> $databaseConfig Gets the base path, returns the contents of config/database.php
 * @param list<string> $packages Packages linked besides the core, config, clock, database and sqlite ones
 * @param array<string, string> $files Further files, keyed by their path below the base path
 * @param bool $removeWithTests False for a project built when a file is loaded, which a
 *                              removeTemporaryDirectories() of another file must not delete
 * @return string The base path
 */
function workerDatabaseProject(
    Closure $databaseConfig,
    array $packages = [],
    array $files = [],
    bool $removeWithTests = true,
): string {
    $root = dirname(__DIR__, 3);
    $base = newTemporaryDirectory($removeWithTests);

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/database/migrations", 0755, true);

    foreach ([...['core', 'clock', 'config', 'database', 'database-sqlite'], ...$packages] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/database.php",
        '<?php' . "\n\nreturn " . var_export($databaseConfig($base), true) . ";\n",
    );
    file_put_contents("$base/database/migrations/2026_01_01_000001_create_widgets_table.php", <<<'PHP'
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

    foreach ($files as $path => $contents) {
        $directory = dirname("$base/$path");

        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        file_put_contents("$base/$path", $contents);
    }

    return $base;
}

/**
 * The names of the tables in a SQLite database file, read with a plain PDO.
 *
 * @return list<string>
 */
function sqliteTables(
    string $file,
): array {
    $pdo = new PDO("sqlite:$file");

    return $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(
        PDO::FETCH_COLUMN,
    );
}
