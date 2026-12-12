<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Integration;

use App\QueryBuilderPlugin\Plugin\LimitPlugin;
use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Query\QueryBuilderInterface;

/**
 * Build a project whose vendor/marko/* link to this monorepo and whose app/ links to the
 * fixture app module, with an in-memory SQLite database, for booting a real application.
 */
function queryBuilderPluginProject(): string
{
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-query-builder-plugin-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);

    foreach (['core', 'clock', 'database', 'database-sqlite'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    symlink("$root/packages/database-sqlite/tests/Fixtures/QueryBuilderPluginApp", "$base/app");

    file_put_contents(
        "$base/config/database.php",
        "<?php\n\nreturn ['driver' => 'sqlite', 'database' => ':memory:'];\n",
    );

    return $base;
}

/**
 * Delete a project built by queryBuilderPluginProject(). Symlinks are unlinked, never followed.
 */
function queryBuilderPluginCleanup(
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
            queryBuilderPluginCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('Plugin on QueryBuilderInterface', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = queryBuilderPluginProject();
        $this->app = Application::boot($this->base);

        // Only the booted app can autoload the fixture's classes.
        LimitPlugin::$limits = [];

        $connection = $this->app->container->get(ConnectionInterface::class);
        $connection->execute('CREATE TABLE owners (id INTEGER PRIMARY KEY, name TEXT, active INTEGER)');
        $connection->execute('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT, status TEXT, owner_id INTEGER)');
        $connection->execute("INSERT INTO owners (id, name, active) VALUES (1, 'Ann', 1), (2, 'Bob', 0)");
        $connection->execute(
            "INSERT INTO items (id, name, status, owner_id) VALUES
                (1, 'a', 'open', 1), (2, 'b', 'open', 1), (3, 'c', 'open', 2), (4, 'd', 'closed', 1)",
        );
    });

    afterEach(function (): void {
        $this->app->shutdown();
        queryBuilderPluginCleanup($this->base);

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
    });

    it('runs a plugin on QueryBuilderInterface', function (): void {
        $rows = $this->app->container->get(QueryBuilderInterface::class)
            ->table('items')
            ->where('status', '=', 'open')
            ->orderBy('id')
            ->limit(5)
            ->get();

        expect($rows)->toHaveCount(1)
            ->and($rows[0]['name'])->toBe('a')
            ->and(LimitPlugin::$limits)->toBe([5]);
    });

    it('runs a query with a plugged subquery that has bindings', function (): void {
        $subquery = $this->app->container->get(QueryBuilderInterface::class)
            ->table('owners')
            ->whereColumn('owners.id', '=', 'items.owner_id')
            ->where('owners.active', '=', 1);

        $rows = $this->app->container->get(QueryBuilderInterface::class)
            ->table('items')
            ->where('status', '=', 'open')
            ->whereExists($subquery)
            ->orderBy('id')
            ->get();

        expect(array_column($rows, 'name'))->toBe(['a', 'b']);
    });
});
