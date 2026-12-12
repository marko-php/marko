<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Feature\LongPasswordLogin;

use Marko\Authentication\AuthManager;
use Marko\Core\Application;
use Marko\Session\Contracts\SessionInterface;

/**
 * Build a project with marko/hashing set to bcrypt, the real session driver and an app module
 * whose user provider does what the docs tell apps to do (needsRehash(), hash(), store). The one
 * account's stored hash is the Argon2id hash of $password, kept in storage/stored-hash.txt.
 * Returns the project's base path.
 */
function longPasswordLoginProject(
    string $password,
): string {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-long-password-login-' . bin2hex(random_bytes(6));
    $namespace = 'LongPasswordLogin' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/storage/sessions", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    $packages = [
        'core',
        'routing',
        'config',
        'clock',
        'session',
        'session-file',
        'cache',
        'cache-array',
        'authentication',
        'hashing',
    ];

    foreach ($packages as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/authentication.php",
        <<<'PHP'
            <?php

            return [
                'default' => ['guard' => 'main', 'provider' => 'users'],
                'guards' => ['main' => ['driver' => 'session', 'provider' => 'users']],
            ];
            PHP,
    );

    file_put_contents(
        "$base/config/session.php",
        <<<'PHP'
            <?php

            return ['path' => 'storage/sessions'];
            PHP,
    );

    file_put_contents(
        "$base/storage/stored-hash.txt",
        password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]),
    );

    file_put_contents(
        "$base/app/shop/composer.json",
        json_encode([
            'name' => 'app/shop',
            'require' => ['marko/authentication' => '*'],
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    file_put_contents(
        "$base/app/shop/module.php",
        <<<PHP
            <?php

            declare(strict_types=1);

            use Marko\\Authentication\\Contracts\\UserProviderInterface;
            use $namespace\\ShopUserProvider;

            return [
                'bindings' => [
                    UserProviderInterface::class => ShopUserProvider::class,
                ],
                'arguments' => [
                    ShopUserProvider::class => ['hashFile' => '$base/storage/stored-hash.txt'],
                ],
            ];
            PHP,
    );

    file_put_contents(
        "$base/app/shop/src/ShopUserProvider.php",
        <<<PHP
            <?php

            declare(strict_types=1);

            namespace $namespace;

            use DateTimeImmutable;
            use Marko\\Authentication\\AuthenticatableInterface;
            use Marko\\Authentication\\Contracts\\PasswordHasherInterface;
            use Marko\\Authentication\\Contracts\\UserProviderInterface;
            use Marko\\Testing\\Fake\\FakeAuthenticatable;

            readonly class ShopUserProvider implements UserProviderInterface
            {
                public function __construct(
                    private PasswordHasherInterface \$passwordHasher,
                    private string \$hashFile,
                ) {}

                public function retrieveById(
                    int|string \$identifier,
                ): ?AuthenticatableInterface {
                    return \$this->account();
                }

                public function retrieveByCredentials(
                    array \$credentials,
                ): ?AuthenticatableInterface {
                    return \$this->account();
                }

                public function validateCredentials(
                    AuthenticatableInterface \$user,
                    array \$credentials,
                ): bool {
                    return \$this->passwordHasher->verify(\$credentials['password'], \$user->getAuthPassword());
                }

                public function rehashPasswordIfNeeded(
                    AuthenticatableInterface \$user,
                    array \$credentials,
                ): void {
                    if (\$this->passwordHasher->needsRehash(\$user->getAuthPassword())) {
                        file_put_contents(\$this->hashFile, \$this->passwordHasher->hash(\$credentials['password']));
                    }
                }

                public function retrieveByRememberToken(
                    int|string \$identifier,
                    string \$token,
                ): ?AuthenticatableInterface {
                    return null;
                }

                public function updateRememberToken(
                    AuthenticatableInterface \$user,
                    ?string \$token,
                    ?DateTimeImmutable \$expiresAt,
                ): void {}

                private function account(): FakeAuthenticatable
                {
                    return new FakeAuthenticatable(password: (string) file_get_contents(\$this->hashFile));
                }
            }
            PHP,
    );

    return $base;
}

/**
 * Delete a project built by longPasswordLoginProject(). Symlinks are unlinked, never followed.
 */
function longPasswordLoginCleanup(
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
            longPasswordLoginCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('a login whose Argon2 hash cannot be renewed with bcrypt', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        $keys = [
            'APP_ENV',
            'MARKO_ENV',
            'DISCOVERY_CACHE_ENABLED',
            'DISCOVERY_CACHE_PATH',
            'HASH_DRIVER',
            'BCRYPT_COST',
            'ARGON2_MEMORY',
            'ARGON2_TIME',
            'ARGON2_THREADS',
        ];

        foreach ($keys as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $_ENV['HASH_DRIVER'] = 'bcrypt';
        $_ENV['BCRYPT_COST'] = '4';
        $_ENV['ARGON2_MEMORY'] = '1024';
        $_ENV['ARGON2_TIME'] = '1';

        $this->base = null;
        $this->app = null;
    });

    afterEach(function (): void {
        $this->app?->container->get(SessionInterface::class)->discard();
        $this->app?->shutdown();

        if ($this->base !== null) {
            longPasswordLoginCleanup($this->base);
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

    it('logs in with a long password whose argon2 hash cannot be renewed with bcrypt', function (): void {
        $password = str_repeat('a', 100);
        $this->base = longPasswordLoginProject($password);
        $storedBefore = file_get_contents("$this->base/storage/stored-hash.txt");
        $this->app = Application::boot($this->base);
        $this->app->container->get(SessionInterface::class)->start();
        $guard = $this->app->container->get(AuthManager::class)->guard();

        expect($guard->attempt(['email' => 'shopper@example.com', 'password' => $password]))->toBeTrue()
            ->and($guard->check())->toBeTrue()
            ->and(file_get_contents("$this->base/storage/stored-hash.txt"))->toBe($storedBefore);
    })->skip(!defined('PASSWORD_ARGON2ID'), 'PHP has no Argon2');

    it('renews the argon2 hash of a short password at login', function (): void {
        $this->base = longPasswordLoginProject('secret');
        $this->app = Application::boot($this->base);
        $this->app->container->get(SessionInterface::class)->start();
        $guard = $this->app->container->get(AuthManager::class)->guard();

        $loggedIn = $guard->attempt(['email' => 'shopper@example.com', 'password' => 'secret']);
        $storedAfter = file_get_contents("$this->base/storage/stored-hash.txt");

        expect($loggedIn)->toBeTrue()
            ->and($storedAfter)->toStartWith('$2y$')
            ->and(password_verify('secret', $storedAfter))->toBeTrue();
    })->skip(!defined('PASSWORD_ARGON2ID'), 'PHP has no Argon2');
});
