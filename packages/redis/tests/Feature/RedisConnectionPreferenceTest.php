<?php

declare(strict_types=1);

namespace Marko\Redis\Tests\Feature;

use Marko\Core\Application;
use Marko\Redis\RedisConnection;
use Marko\Redis\RedisConnectionFactoryInterface;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module
 * holding a RedisConnection replacement, so the real module.php files run.
 *
 * @return array{base: string, namespace: string}
 */
function redisPreferenceProject(): array
{
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-redis-preference-' . bin2hex(random_bytes(6));
    $namespace = 'RedisPreference' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach (['core', 'config', 'redis'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/redis.php",
        <<<'PHP'
            <?php

            return [
                'connections' => [
                    'default' => [
                        'host' => 'redis.default.example.com',
                        'port' => 6379,
                        'password' => 'secret',
                        'database' => 1,
                        'scheme' => 'tcp',
                    ],
                    'cache' => [
                        'host' => 'redis.cache.example.com',
                        'port' => 6380,
                        'password' => null,
                        'database' => 4,
                        'scheme' => 'tls',
                    ],
                ],
            ];
            PHP,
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
        "$base/app/shop/src/AppRedisConnection.php",
        <<<PHP
            <?php

            declare(strict_types=1);

            namespace $namespace;

            use Marko\Core\Attributes\Preference;
            use Marko\Redis\RedisConnection;

            #[Preference(replaces: RedisConnection::class)]
            class AppRedisConnection extends RedisConnection
            {
                public function connectionParameters(): array
                {
                    return [...parent::connectionParameters(), 'timeout' => 1.5];
                }
            }
            PHP,
    );

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * Delete a project built by redisPreferenceProject(). Symlinks are unlinked, never followed.
 */
function redisPreferenceCleanup(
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
            redisPreferenceCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('Redis connection resolution', function (): void {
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
            redisPreferenceCleanup($this->base);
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

    it('builds the Preference of RedisConnection', function (): void {
        $project = redisPreferenceProject();
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $factory = $this->app->container->get(RedisConnectionFactoryInterface::class);

        expect($factory->connection('default')::class)->toBe($project['namespace'] . '\AppRedisConnection');
    });

    it('passes each named connection its own settings', function (): void {
        $project = redisPreferenceProject();
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $replacement = $project['namespace'] . '\AppRedisConnection';

        $factory = $this->app->container->get(RedisConnectionFactoryInterface::class);
        /** @var RedisConnection $default */
        $default = $factory->connection('default');
        /** @var RedisConnection $cache */
        $cache = $factory->connection('cache');

        expect($default)->toBeInstanceOf($replacement)
            ->and($default->host)->toBe('redis.default.example.com')
            ->and($default->port)->toBe(6379)
            ->and($default->password)->toBe('secret')
            ->and($default->database)->toBe(1)
            ->and($default->scheme)->toBe('tcp')
            ->and($default->connectionParameters())->toHaveKey('timeout', 1.5)
            ->and($cache)->toBeInstanceOf($replacement)
            ->and($cache->host)->toBe('redis.cache.example.com')
            ->and($cache->port)->toBe(6380)
            ->and($cache->password)->toBeNull()
            ->and($cache->database)->toBe(4)
            ->and($cache->scheme)->toBe('tls')
            ->and($cache->connectionParameters())->toHaveKey('timeout', 1.5);
    });

    it('returns the same connection for the same name', function (): void {
        $project = redisPreferenceProject();
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $factory = $this->app->container->get(RedisConnectionFactoryInterface::class);
        $first = $factory->connection('default');

        expect($factory->connection('default'))->toBe($first)
            ->and($first)->toBeInstanceOf($project['namespace'] . '\AppRedisConnection')
            ->and($factory->connection('cache'))->not->toBe($first);
    });
});
