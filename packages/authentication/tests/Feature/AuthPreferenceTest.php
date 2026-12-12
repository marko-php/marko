<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Feature;

use Marko\Authentication\AuthManager;
use Marko\Authentication\Contracts\LoginThrottleInterface;
use Marko\Authentication\Contracts\PasswordHasherInterface;
use Marko\Authentication\Exceptions\TooManyLoginAttemptsException;
use Marko\Authentication\Throttle\LoginThrottle;
use Marko\Core\Application;
use ReflectionProperty;
use Time\Duration;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module
 * holding the given classes (one class per file), so the real module.php files run.
 *
 * @param array<string, string> $classes Class name => class body
 * @return array{base: string, namespace: string}
 */
function authPreferenceProject(
    array $classes,
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-auth-preference-' . bin2hex(random_bytes(6));
    $namespace = 'AuthPreference' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    $packages = [
        'core',
        'routing',
        'config',
        'clock',
        'session',
        'cache',
        'cache-array',
        'authentication',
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
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    file_put_contents(
        "$base/app/shop/module.php",
        <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\Authentication\Contracts\UserProviderInterface;
            use Marko\Session\Contracts\SessionInterface;
            use Marko\Testing\Fake\FakeSession;
            use Marko\Testing\Fake\FakeUserProvider;

            return [
                'bindings' => [
                    SessionInterface::class => FakeSession::class,
                    UserProviderInterface::class => fn (): UserProviderInterface => new FakeUserProvider(),
                ],
                'singletons' => [
                    SessionInterface::class,
                ],
            ];
            PHP,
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
 * Delete a project built by authPreferenceProject(). Symlinks are unlinked, never followed.
 */
function authPreferenceCleanup(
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
            authPreferenceCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('authentication Preferences', function (): void {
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
            authPreferenceCleanup($this->base);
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

    it('uses the Preference of LoginThrottle with the configured limits', function (): void {
        $project = authPreferenceProject([
            'StrictThrottle' => <<<'PHP'
                use Marko\Authentication\Throttle\LoginThrottle;
                use Marko\Core\Attributes\Preference;

                #[Preference(replaces: LoginThrottle::class)]
                readonly class StrictThrottle extends LoginThrottle {}
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $credentials = ['identifier' => 'jane@example.com', 'password' => 'secret'];

        $throttle = $this->app->container->get(LoginThrottleInterface::class);
        $read = fn (string $property): mixed => new ReflectionProperty(LoginThrottle::class, $property)->getValue(
            $throttle,
        );

        expect($throttle)->toBeInstanceOf($project['namespace'] . '\StrictThrottle')
            ->and($this->app->container->get(LoginThrottleInterface::class))->toBe($throttle)
            ->and($read('decay'))->toEqual(Duration::fromSeconds(90))
            ->and($read('lockout'))->toEqual(Duration::fromSeconds(45))
            ->and($read('maxLockout'))->toEqual(Duration::fromSeconds(7200));

        $throttle->recordFailure('main', $credentials);
        $throttle->ensureNotLockedOut('main', $credentials);
        $throttle->recordFailure('main', $credentials);

        expect(fn () => $throttle->ensureNotLockedOut('main', $credentials))
            ->toThrow(TooManyLoginAttemptsException::class);
    });

    it('uses the Preference of BcryptPasswordHasher with the configured cost', function (): void {
        $project = authPreferenceProject([
            'AuditedHasher' => <<<'PHP'
                use Marko\Authentication\Hashing\BcryptPasswordHasher;
                use Marko\Core\Attributes\Preference;

                #[Preference(replaces: BcryptPasswordHasher::class)]
                class AuditedHasher extends BcryptPasswordHasher {}
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $hasher = $this->app->container->get(PasswordHasherInterface::class);

        expect($hasher)->toBeInstanceOf($project['namespace'] . '\AuditedHasher')
            ->and($hasher->hash('secret'))->toStartWith('$2y$05$');
    });

    it('uses the Preference of SessionGuard for a session guard', function (): void {
        $project = authPreferenceProject([
            'AuditedSessionGuard' => <<<'PHP'
                use Marko\Authentication\Guard\SessionGuard;
                use Marko\Core\Attributes\Preference;

                #[Preference(replaces: SessionGuard::class)]
                class AuditedSessionGuard extends SessionGuard {}
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $manager = $this->app->container->get(AuthManager::class);
        $guard = $manager->guard();

        expect($guard)->toBeInstanceOf($project['namespace'] . '\AuditedSessionGuard')
            ->and($guard->getName())->toBe('main')
            ->and($manager->guard('main'))->toBe($guard);
    });
});
