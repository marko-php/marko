<?php

declare(strict_types=1);

namespace Marko\PubSub\Redis\Tests\Feature;

use Marko\Core\Application;
use Marko\PubSub\Redis\RedisPubSubConnection;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with the redis config
 * set to values that differ from the constructor defaults, so the real module.php runs.
 * With $withPreference, an app module holds a class that replaces RedisPubSubConnection.
 *
 * @return array{base: string, namespace: string}
 */
function redisPubSubPreferenceProject(
    bool $withPreference,
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-redis-pubsub-preference-' . bin2hex(random_bytes(6));
    $namespace = 'RedisPubSubPreference' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);

    foreach (['core', 'config', 'pubsub', 'pubsub-redis'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/pubsub-redis.php",
        "<?php\n\nreturn [\n"
        . "    'host' => 'redis',\n"
        . "    'port' => 6380,\n"
        . "    'password' => 'secret',\n"
        . "    'database' => 3,\n"
        . "    'scheme' => 'tls',\n"
        . "];\n",
    );
    file_put_contents(
        "$base/config/pubsub.php",
        "<?php\n\nreturn ['prefix' => 'shop:'];\n",
    );

    if ($withPreference) {
        mkdir("$base/app/shop/src", 0755, true);

        file_put_contents(
            "$base/app/shop/composer.json",
            json_encode([
                'name' => 'app/shop',
                'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
                'extra' => ['marko' => ['module' => true]],
            ], JSON_THROW_ON_ERROR),
        );
        file_put_contents(
            "$base/app/shop/src/ShopRedisPubSubConnection.php",
            <<<PHP
                <?php

                declare(strict_types=1);

                namespace $namespace;

                use Marko\Core\Attributes\Preference;
                use Marko\PubSub\Redis\RedisPubSubConnection;

                #[Preference(replaces: RedisPubSubConnection::class)]
                class ShopRedisPubSubConnection extends RedisPubSubConnection {}
                PHP,
        );
    }

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * Delete a project built by redisPubSubPreferenceProject(). Symlinks are unlinked, never followed.
 */
function redisPubSubPreferenceCleanup(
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
            redisPubSubPreferenceCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('Redis pub/sub connection resolution', function (): void {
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
            redisPubSubPreferenceCleanup($this->base);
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
        $project = redisPubSubPreferenceProject(withPreference: false);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $connection = $this->app->container->get(RedisPubSubConnection::class);

        expect($connection::class)->toBe(RedisPubSubConnection::class)
            ->and($connection->host)->toBe('redis')
            ->and($connection->port)->toBe(6380)
            ->and($connection->password)->toBe('secret')
            ->and($connection->database)->toBe(3)
            ->and($connection->prefix)->toBe('shop:')
            ->and($connection->scheme)->toBe('tls');
    });

    it('gives a class that replaces the connection the same config', function (): void {
        $project = redisPubSubPreferenceProject(withPreference: true);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $connection = $this->app->container->get(RedisPubSubConnection::class);

        expect($connection::class)->toBe($project['namespace'] . '\ShopRedisPubSubConnection')
            ->and($connection->host)->toBe('redis')
            ->and($connection->port)->toBe(6380)
            ->and($connection->password)->toBe('secret')
            ->and($connection->database)->toBe(3)
            ->and($connection->prefix)->toBe('shop:')
            ->and($connection->scheme)->toBe('tls')
            ->and($this->app->container->get(RedisPubSubConnection::class))->toBe($connection);
    });
});
