<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Feature;

use Marko\Authentication\Contracts\PasswordHasherInterface;
use Marko\Authentication\Hashing\BcryptPasswordHasher;
use Marko\Authentication\Hashing\HashManagerPasswordHasher;
use Marko\Core\Application;

/**
 * Build a project whose vendor/marko/* link to this monorepo and whose app config sets bcrypt cost 5,
 * so the real module.php files run and the configured cost is told apart from the shipped 12.
 *
 * @param array<int, string> $extraPackages Packages linked next to the authentication ones
 */
function passwordHasherWiringProject(
    array $extraPackages = [],
): string {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-password-hasher-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);

    $packages = [
        'core',
        'routing',
        'config',
        'clock',
        'session',
        'cache',
        'cache-array',
        'authentication',
        ...$extraPackages,
    ];

    foreach ($packages as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/authentication.php",
        "<?php return ['password' => ['bcrypt' => ['cost' => 5]]];\n",
    );

    return $base;
}

/**
 * Delete a project built by passwordHasherWiringProject(). Symlinks are unlinked, never followed.
 */
function passwordHasherWiringCleanup(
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
            passwordHasherWiringCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('password hasher wiring', function (): void {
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

        $this->base = null;
        $this->app = null;
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        if ($this->base !== null) {
            passwordHasherWiringCleanup($this->base);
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
        'resolves the password hasher to BcryptPasswordHasher with the configured cost, with the real module wiring and no marko/hashing',
        function (): void {
            $this->base = passwordHasherWiringProject();
            $this->app = Application::boot($this->base);

            $hasher = $this->app->container->get(PasswordHasherInterface::class);

            expect($hasher)->toBeInstanceOf(BcryptPasswordHasher::class)
                ->and($hasher->hash('secret'))->toStartWith('$2y$05$');
        },
    );

    it(
        'gives Argon2id login hashes for HASH_DRIVER=argon2id, with the real module wiring and marko/hashing',
        function (): void {
            $_ENV['HASH_DRIVER'] = 'argon2id';
            $_ENV['ARGON2_MEMORY'] = '1024';
            $_ENV['ARGON2_TIME'] = '1';
            $this->base = passwordHasherWiringProject(['hashing']);
            $this->app = Application::boot($this->base);

            $hasher = $this->app->container->get(PasswordHasherInterface::class);
            $hash = $hasher->hash('secret');

            expect($hasher)->toBeInstanceOf(HashManagerPasswordHasher::class)
                ->and($hash)->toStartWith('$argon2id$')
                ->and($hasher->verify('secret', $hash))->toBeTrue();
        },
    );
});
