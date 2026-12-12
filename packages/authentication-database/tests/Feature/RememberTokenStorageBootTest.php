<?php

declare(strict_types=1);

namespace Marko\Authentication\Database\Tests\Feature;

use Marko\Authentication\AuthManager;
use Marko\Authentication\Database\Repository\RememberTokenRepository;
use Marko\Authentication\Tests\Fixtures\InMemoryRememberTokenStorage;
use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use ReflectionProperty;

/**
 * Build a project whose vendor/marko/* link to this monorepo, so the real module.php files run. It holds
 * marko/authentication-database and a SQLite database, and no marko/admin-auth. The app module may
 * add bindings of its own.
 *
 * @param string $extraBindings Source of extra entries for the app module's 'bindings' array
 * @return string The project path
 */
function rememberTokenBootProject(
    string $extraBindings = '',
): string {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-remember-token-boot-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/storage", 0755, true);
    mkdir("$base/app/shop", 0755, true);

    $packages = [
        'core',
        'cli',
        'routing',
        'config',
        'clock',
        'session',
        'cache',
        'cache-array',
        'ratelimiter',
        'validation',
        'database',
        'database-sqlite',
        'authentication',
        'authentication-database',
    ];

    foreach ($packages as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/database.php",
        "<?php\n\nreturn ['driver' => 'sqlite', 'database' => '$base/storage/database.sqlite'];\n",
    );

    file_put_contents(
        "$base/config/authentication.php",
        <<<'PHP'
            <?php

            return [
                'default' => ['guard' => 'main', 'provider' => 'users'],
                'guards' => ['main' => ['driver' => 'session', 'provider' => 'users']],
                'password' => ['bcrypt' => ['cost' => 5]],
                'throttle' => [
                    'max_attempts' => 2,
                    'decay_seconds' => 90,
                    'lockout_seconds' => 45,
                    'max_lockout_seconds' => 7200,
                ],
            ];
            PHP,
    );

    file_put_contents(
        "$base/app/shop/composer.json",
        json_encode([
            'name' => 'app/shop',
            'require' => ['marko/authentication' => '*'],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    file_put_contents(
        "$base/app/shop/module.php",
        <<<PHP
            <?php

            declare(strict_types=1);

            use Marko\\Authentication\\Contracts\\RememberTokenStorageInterface;
            use Marko\\Authentication\\Contracts\\UserProviderInterface;
            use Marko\\Authentication\\Tests\\Fixtures\\InMemoryRememberTokenStorage;
            use Marko\\Session\\Contracts\\SessionInterface;
            use Marko\\Testing\\Fake\\FakeSession;
            use Marko\\Testing\\Fake\\FakeUserProvider;

            return [
                'bindings' => [
                    SessionInterface::class => FakeSession::class,
                    UserProviderInterface::class => fn (): UserProviderInterface => new FakeUserProvider(),
                    $extraBindings
                ],
                'singletons' => [
                    SessionInterface::class,
                ],
            ];
            PHP,
    );

    return $base;
}

/**
 * Delete a project built by rememberTokenBootProject(). Symlinks are unlinked, never followed.
 */
function rememberTokenBootCleanup(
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
            rememberTokenBootCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('remember token storage', function (): void {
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
            rememberTokenBootCleanup($this->base);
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

    it(
        'gives AuthManager the database storage with marko/authentication-database loaded and no other binding',
        function (): void {
            $this->base = rememberTokenBootProject();
            $this->app = Application::boot($this->base);

            $storage = new ReflectionProperty(AuthManager::class, 'rememberTokenStorage');

            expect(get_debug_type($storage->getValue($this->app->container->get(AuthManager::class))))
                ->toBe(RememberTokenRepository::class);
        },
    );

    it('lets an app\'s own RememberTokenStorageInterface binding win', function (): void {
        $this->base = rememberTokenBootProject(
            'RememberTokenStorageInterface::class => InMemoryRememberTokenStorage::class,',
        );
        $this->app = Application::boot($this->base);

        $storage = new ReflectionProperty(AuthManager::class, 'rememberTokenStorage');

        expect(get_debug_type($storage->getValue($this->app->container->get(AuthManager::class))))
            ->toBe(InMemoryRememberTokenStorage::class);
    });

    it('runs auth:clear-tokens without marko/admin-auth installed', function (): void {
        $this->base = rememberTokenBootProject();
        $this->app = Application::boot($this->base);

        $migrated = runIntegrationCommand($this->app, 'db:migrate', ['--generate', '--no-interaction']);
        $cleared = runIntegrationCommand($this->app, 'auth:clear-tokens', ['--no-interaction']);

        expect($migrated['exitCode'])->toBe(0, $migrated['output'])
            ->and($cleared['exitCode'])->toBe(0, $cleared['output'])
            ->and($cleared['output'])->toContain('No expired tokens to clear.');
    });

    it('creates the remember_tokens table with db:migrate', function (): void {
        $this->base = rememberTokenBootProject();
        $this->app = Application::boot($this->base);

        $migrated = runIntegrationCommand($this->app, 'db:migrate', ['--generate', '--no-interaction']);
        $tables = array_column(
            $this->app->container->get(ConnectionInterface::class)->query(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'remember_tokens'",
            ),
            'name',
        );

        expect($migrated['exitCode'])->toBe(0, $migrated['output'])
            ->and($tables)->toBe(['remember_tokens']);
    });
});
