<?php

declare(strict_types=1);

namespace Marko\PubSub\PgSql\Tests\Feature;

use Marko\Core\Application;
use Marko\PubSub\PgSql\PgSqlPubSubConnection;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module
 * holding the given classes (one class per file), so the real module.php files run.
 *
 * @param array<string, string> $classes Class name => class body
 * @return array{base: string, namespace: string}
 */
function pgSqlPubSubPreferenceProject(
    array $classes,
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-pgsql-pubsub-preference-' . bin2hex(random_bytes(6));
    $namespace = 'PgSqlPubSubPreference' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach (['core', 'config', 'pubsub', 'pubsub-pgsql'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/pubsub-pgsql.php",
        "<?php\n\nreturn [\n"
        . "    'host' => 'pg',\n"
        . "    'port' => 5433,\n"
        . "    'user' => 'app',\n"
        . "    'password' => 'secret',\n"
        . "    'database' => 'shop',\n"
        . "    'sslmode' => 'verify-full',\n"
        . "];\n",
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
 * Delete a project built by pgSqlPubSubPreferenceProject(). Symlinks are unlinked, never followed.
 */
function pgSqlPubSubPreferenceCleanup(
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
            pgSqlPubSubPreferenceCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('PgSqlPubSubConnection resolution', function (): void {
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
            pgSqlPubSubPreferenceCleanup($this->base);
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

    it('builds the connection from config', function (): void {
        $project = pgSqlPubSubPreferenceProject([]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $connection = $this->app->container->get(PgSqlPubSubConnection::class);

        expect($connection::class)->toBe(PgSqlPubSubConnection::class)
            ->and($connection->host)->toBe('pg')
            ->and($connection->port)->toBe(5433)
            ->and($connection->user)->toBe('app')
            ->and($connection->password)->toBe('secret')
            ->and($connection->database)->toBe('shop')
            ->and($connection->sslMode)->toBe('verify-full')
            ->and($connection->prefix)->toBe('marko_');
    });

    it('gives a class that replaces the connection the same config', function (): void {
        $project = pgSqlPubSubPreferenceProject([
            'AuditedConnection' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\PubSub\PgSql\PgSqlPubSubConnection;

                #[Preference(replaces: PgSqlPubSubConnection::class)]
                class AuditedConnection extends PgSqlPubSubConnection {}
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $connection = $this->app->container->get(PgSqlPubSubConnection::class);

        expect($connection::class)->toBe($project['namespace'] . '\AuditedConnection')
            ->and($connection->host)->toBe('pg')
            ->and($connection->port)->toBe(5433)
            ->and($connection->user)->toBe('app')
            ->and($connection->password)->toBe('secret')
            ->and($connection->database)->toBe('shop')
            ->and($connection->sslMode)->toBe('verify-full')
            ->and($connection->prefix)->toBe('marko_');
    });
});
