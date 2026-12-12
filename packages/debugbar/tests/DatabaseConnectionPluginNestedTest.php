<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Connection\ConnectionFactoryInterface;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Debugbar\Data\QueryRecord;
use Marko\Debugbar\Debugbar;

const DEBUGBAR_NESTED_SELECT = 'SELECT name FROM items';

/**
 * Build a project whose vendor/marko/* link to this monorepo, booted with the readwrite driver on
 * SQLite files: the primary and every replica have a file of their own. A replica with no rows given
 * has no items table, so a query on it fails. The replica selector always takes the first replica
 * that is left, so the order of $replicaRows is the order the replicas are tried in.
 *
 * @param list<?string> $replicaRows The name of the one row in each replica, or null for a replica with no table
 * @return array{base: string, app: Application, debugbar: Debugbar}
 */
function debugbarReadWriteApp(
    array $replicaRows,
): array {
    $root = dirname(__DIR__, 3);
    $base = sys_get_temp_dir() . '/marko-debugbar-nested-' . bin2hex(random_bytes(6));
    $namespace = 'DebugbarNested' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/storage", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    $packages = [
        'core',
        'clock',
        'config',
        'database',
        'database-sqlite',
        'database-readwrite',
        'debugbar',
        'log',
        'routing',
        'view',
    ];

    foreach ($packages as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    $reads = [];

    foreach ($replicaRows as $index => $name) {
        $file = "$base/storage/replica-$index.sqlite";
        $pdo = new PDO("sqlite:$file");

        if ($name !== null) {
            $pdo->exec('CREATE TABLE items (name TEXT NOT NULL)');
            $pdo->exec("INSERT INTO items (name) VALUES ('$name')");
        }

        $reads[] = ['driver' => 'sqlite', 'database' => $file];
    }

    $primary = new PDO("sqlite:$base/storage/primary.sqlite");
    $primary->exec('CREATE TABLE items (name TEXT NOT NULL)');
    $primary->exec("INSERT INTO items (name) VALUES ('primary')");

    file_put_contents(
        "$base/config/database.php",
        '<?php return ' . var_export([
            'driver' => 'readwrite',
            'connections' => [
                'write' => ['driver' => 'sqlite', 'database' => "$base/storage/primary.sqlite"],
                'read' => $reads,
            ],
        ], true) . ';',
    );

    file_put_contents(
        "$base/app/shop/composer.json",
        json_encode([
            'name' => 'app/shop',
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    file_put_contents(
        "$base/app/shop/src/FirstReplicaSelector.php",
        <<<PHP
            <?php

            declare(strict_types=1);

            namespace $namespace;

            use Marko\\Core\\Attributes\\Preference;
            use Marko\\Database\\Connection\\ConnectionInterface;
            use Marko\\Database\\ReadWrite\\Replica\\RandomReplicaSelector;

            #[Preference(replaces: RandomReplicaSelector::class)]
            readonly class FirstReplicaSelector extends RandomReplicaSelector
            {
                public function select(
                    array \$replicas,
                ): ConnectionInterface {
                    return \$replicas[array_key_first(\$replicas)];
                }
            }
            PHP,
    );

    putenv('APP_ENV=local');
    putenv('DEBUGBAR_ENABLED=true');
    $_ENV['APP_ENV'] = 'local';
    $_ENV['DEBUGBAR_ENABLED'] = 'true';

    $app = Application::boot($base);
    $debugbar = $app->container->get(Debugbar::class);
    (new ReflectionProperty(Debugbar::class, 'capturing'))->setValue($debugbar, true);

    return ['base' => $base, 'app' => $app, 'debugbar' => $debugbar];
}

/**
 * A connection of the readwrite app's own driver, made by its factory, on a file of its own.
 */
function debugbarPlainConnection(
    Application $app,
    string $file,
): ConnectionInterface {
    return $app->container->get(ConnectionFactoryInterface::class)->make(
        DatabaseConfig::fromArray(['driver' => 'sqlite', 'database' => $file]),
    );
}

/**
 * @return list<QueryRecord> The records of $sql, in the order they were recorded
 */
function debugbarRecordsOf(
    Debugbar $debugbar,
    string $sql,
): array {
    return array_values(array_filter(
        $debugbar->queries(),
        fn (QueryRecord $query): bool => $query->sql === $sql,
    ));
}

function debugbarRemoveDirectory(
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
            debugbarRemoveDirectory("$path/$item");
        }
    }

    rmdir($path);
}

describe('DatabaseConnectionPlugin with a read write connection', function (): void {
    beforeEach(function (): void {
        Debugbar::forgetCurrent();

        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DEBUGBAR_ENABLED', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = null;
        $this->app = null;
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        if ($this->base !== null) {
            debugbarRemoveDirectory($this->base);
        }

        foreach ($this->savedEnv as $key => [$env, $process]) {
            unset($_ENV[$key]);
            putenv($key);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($process !== false) {
                putenv("$key=$process");
            }
        }

        Debugbar::forgetCurrent();
    });

    it('records a query once when a read write connection passes it to a node', function (): void {
        ['base' => $this->base, 'app' => $this->app, 'debugbar' => $debugbar] = debugbarReadWriteApp(['replica']);
        $connection = $this->app->container->get(ConnectionInterface::class);

        $rows = $connection->query(DEBUGBAR_NESTED_SELECT);

        $records = debugbarRecordsOf($debugbar, DEBUGBAR_NESTED_SELECT);

        expect($rows)->toBe([['name' => 'replica']])
            ->and($records)->toHaveCount(1)
            ->and($records[0]->rows)->toBe(1);
    });

    it('records the same statement twice when it runs twice', function (): void {
        ['base' => $this->base, 'app' => $this->app, 'debugbar' => $debugbar] = debugbarReadWriteApp(['replica']);
        $connection = $this->app->container->get(ConnectionInterface::class);

        $connection->query(DEBUGBAR_NESTED_SELECT);
        $connection->query(DEBUGBAR_NESTED_SELECT);

        expect(debugbarRecordsOf($debugbar, DEBUGBAR_NESTED_SELECT))->toHaveCount(2);
    });

    it('records a statement after an earlier run of it failed', function (): void {
        ['base' => $this->base, 'app' => $this->app, 'debugbar' => $debugbar] = debugbarReadWriteApp(['replica']);
        $plain = debugbarPlainConnection($this->app, "$this->base/storage/plain.sqlite");

        try {
            $plain->query(DEBUGBAR_NESTED_SELECT);
        } catch (Throwable) {
            // The table does not exist yet: the call ends without its after hook.
        }

        $plain->execute('CREATE TABLE items (name TEXT NOT NULL)');
        $plain->execute("INSERT INTO items (name) VALUES ('plain')");
        $before = microtime(true);

        $rows = $plain->query(DEBUGBAR_NESTED_SELECT);

        $records = debugbarRecordsOf($debugbar, DEBUGBAR_NESTED_SELECT);

        expect($rows)->toBe([['name' => 'plain']])
            ->and($records)->toHaveCount(1)
            ->and($records[0]->rows)->toBe(1)
            ->and($records[0]->start)->toBeGreaterThanOrEqual($before);
    });

    it('records a query once when a replica fails and the next one answers it', function (): void {
        ['base' => $this->base, 'app' => $this->app, 'debugbar' => $debugbar] = debugbarReadWriteApp([null, 'second']);
        $connection = $this->app->container->get(ConnectionInterface::class);

        $first = $connection->query(DEBUGBAR_NESTED_SELECT);
        $between = microtime(true);
        $second = $connection->query(DEBUGBAR_NESTED_SELECT);

        $records = debugbarRecordsOf($debugbar, DEBUGBAR_NESTED_SELECT);

        expect($first)->toBe([['name' => 'second']])
            ->and($second)->toBe([['name' => 'second']])
            ->and($records)->toHaveCount(2)
            ->and($records[0]->rows)->toBe(1)
            ->and($records[1]->rows)->toBe(1)
            ->and($records[0]->start)->toBeLessThanOrEqual($between)
            ->and($records[1]->start)->toBeGreaterThanOrEqual($between);
    });

    it('records a statement on one connection after it failed on another', function (): void {
        ['base' => $this->base, 'app' => $this->app, 'debugbar' => $debugbar] = debugbarReadWriteApp(['replica']);
        $plain = debugbarPlainConnection($this->app, "$this->base/storage/plain.sqlite");

        try {
            $plain->query(DEBUGBAR_NESTED_SELECT);
        } catch (Throwable) {
            // The table does not exist: the call ends without its after hook.
        }

        $rows = $this->app->container->get(ConnectionInterface::class)->query(DEBUGBAR_NESTED_SELECT);

        $records = debugbarRecordsOf($debugbar, DEBUGBAR_NESTED_SELECT);

        expect($rows)->toBe([['name' => 'replica']])
            ->and($records)->toHaveCount(1)
            ->and($records[0]->rows)->toBe(1);
    });
});
