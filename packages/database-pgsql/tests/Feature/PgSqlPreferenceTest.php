<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Feature;

use Marko\Core\Application;
use Marko\Core\Container\ObjectFactoryInterface;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Connection\ConnectionFactoryInterface;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\PgSql\Connection\PgSqlConnection;
use Marko\Database\PgSql\Query\PgSqlQueryBuilderFactory;
use Marko\Database\Query\QueryBuilderFactoryInterface;
use Marko\Database\Query\QueryBuilderInterface;
use Marko\Database\Query\SqlQueryBuilder;
use ReflectionProperty;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module
 * holding the given classes (one class per file), so the real module.php files run.
 *
 * @param array<string, string> $classes Class name => class body
 * @return array{base: string, namespace: string}
 */
function pgsqlPreferenceProject(
    array $classes,
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-pgsql-preference-' . bin2hex(random_bytes(6));
    $namespace = 'PgSqlPreference' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach (['core', 'clock', 'config', 'database', 'database-pgsql'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/database.php",
        "<?php\n\nreturn ['driver' => 'pgsql', 'host' => 'localhost', 'port' => 1, 'database' => 'app', 'username' => 'app', 'password' => 'secret'];\n",
    );

    file_put_contents(
        "$base/app/shop/composer.json",
        json_encode([
            'name' => 'app/shop',
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    foreach ($classes as $name => $body) {
        file_put_contents(
            "$base/app/shop/src/$name.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n$body\n",
        );
    }

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * Delete a project built by pgsqlPreferenceProject(). Symlinks are unlinked, never followed.
 */
function pgsqlPreferenceCleanup(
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
            pgsqlPreferenceCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * @return array<string, string>
 */
function pgsqlConnectionPreferenceClasses(): array
{
    return [
        'AppConnection' => <<<'PHP'
            use Marko\Core\Attributes\Preference;
            use Marko\Database\PgSql\Connection\PgSqlConnection;

            #[Preference(replaces: PgSqlConnection::class)]
            class AppConnection extends PgSqlConnection {}
            PHP,
    ];
}

/**
 * @return array<string, string>
 */
function pgsqlQueryBuilderPreferenceClasses(): array
{
    return [
        'AppQueryBuilder' => <<<'PHP'
            use Marko\Core\Attributes\Preference;
            use Marko\Database\PgSql\Query\PgSqlQueryBuilder;

            #[Preference(replaces: PgSqlQueryBuilder::class)]
            class AppQueryBuilder extends PgSqlQueryBuilder {}
            PHP,
    ];
}

describe('PostgreSQL class Preferences', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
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
            pgsqlPreferenceCleanup($this->base);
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
    });

    it('builds the Preference of the connection through the connection factory', function (): void {
        $project = pgsqlPreferenceProject(pgsqlConnectionPreferenceClasses());
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $replacement = $project['namespace'] . '\AppConnection';
        $container = $this->app->container;

        $made = $container->get(ConnectionFactoryInterface::class)->make(
            DatabaseConfig::fromArray(
                ['driver' => 'pgsql', 'host' => 'localhost', 'port' => 1, 'database' => 'app', 'username' => 'app', 'password' => 'secret'],
            ),
        );

        expect($made)->toBeInstanceOf($replacement)
            ->and($container->get(ConnectionInterface::class))->toBeInstanceOf($replacement);
    });

    it('makes a new connection that is not connected yet on every call', function (): void {
        $project = pgsqlPreferenceProject(pgsqlConnectionPreferenceClasses());
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $container = $this->app->container;
        $factory = $container->get(ConnectionFactoryInterface::class);
        $config = DatabaseConfig::fromArray(
            ['driver' => 'pgsql', 'host' => 'localhost', 'port' => 1, 'database' => 'app', 'username' => 'app', 'password' => 'secret'],
        );

        $first = $factory->make($config);
        $second = $factory->make($config);

        expect($first)->not->toBe($container->get(ConnectionInterface::class))
            ->and($first)->not->toBe($second)
            ->and($first->isConnected())->toBeFalse()
            ->and($second->isConnected())->toBeFalse();
    });

    it('builds the Preference of the query builder through the query builder factory', function (): void {
        $project = pgsqlPreferenceProject(pgsqlQueryBuilderPreferenceClasses());
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $replacement = $project['namespace'] . '\AppQueryBuilder';
        $container = $this->app->container;

        $made = $container->get(QueryBuilderFactoryInterface::class)->create();

        expect($made)->toBeInstanceOf($replacement)
            ->and($container->get(QueryBuilderInterface::class))->toBeInstanceOf($replacement);
    });

    it('gives the query builder the factory\'s own connection', function (): void {
        $project = pgsqlPreferenceProject(pgsqlQueryBuilderPreferenceClasses());
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $other = new PgSqlConnection(
            DatabaseConfig::fromArray(
                ['driver' => 'pgsql', 'host' => 'localhost', 'port' => 1, 'database' => 'app', 'username' => 'app', 'password' => 'secret'],
            ),
        );
        $factory = $this->app->container->get(ObjectFactoryInterface::class)->make(
            PgSqlQueryBuilderFactory::class,
            ['connection' => $other],
        );

        $builder = $factory->create();

        expect(new ReflectionProperty(SqlQueryBuilder::class, 'connection')->getValue($builder))->toBe($other)
            ->and(new ReflectionProperty(SqlQueryBuilder::class, 'queryBuilderFactory')->getValue($builder))->toBe(
                $factory,
            );
    });
});
