<?php

declare(strict_types=1);

namespace Marko\AuthenticationToken\Tests\Feature;

use Marko\Authentication\AuthManager;
use Marko\Core\Application;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module
 * that binds what the token guard needs and holds the given classes (one class per file).
 *
 * @param array<string, string> $classes Class name => class body
 * @return array{base: string, namespace: string}
 */
function tokenGuardPreferenceProject(
    array $classes,
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-token-guard-preference-' . bin2hex(random_bytes(6));
    $namespace = 'TokenGuardPreference' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    $packages = [
        'core',
        'routing',
        'config',
        'clock',
        'session',
        'authentication',
        'authentication-token',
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
                'guards' => ['main' => ['driver' => 'token', 'provider' => 'users']],
            ];
            PHP,
    );

    file_put_contents(
        "$base/app/shop/composer.json",
        json_encode([
            'name' => 'app/shop',
            'require' => ['marko/authentication-token' => '*'],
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
            use Marko\AuthenticationToken\Contracts\TokenRepositoryInterface;
            use Marko\AuthenticationToken\Tests\Fixtures\InMemoryTokenRepository;
            use Marko\Core\Event\EventDispatcherInterface;
            use Marko\Database\Config\DatabaseTimezoneConfig;
            use Marko\Session\Contracts\SessionInterface;
            use Marko\Testing\Fake\FakeEventDispatcher;
            use Marko\Testing\Fake\FakeSession;
            use Marko\Testing\Fake\FakeUserProvider;

            return [
                'bindings' => [
                    SessionInterface::class => FakeSession::class,
                    UserProviderInterface::class => fn (): UserProviderInterface => new FakeUserProvider(),
                    TokenRepositoryInterface::class => InMemoryTokenRepository::class,
                    EventDispatcherInterface::class => FakeEventDispatcher::class,
                    DatabaseTimezoneConfig::class => fn (): DatabaseTimezoneConfig => DatabaseTimezoneConfig::fromName('UTC'),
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
 * Delete a project built by tokenGuardPreferenceProject(). Symlinks are unlinked, never followed.
 */
function tokenGuardPreferenceCleanup(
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
            tokenGuardPreferenceCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('authentication-token Preferences', function (): void {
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
            tokenGuardPreferenceCleanup($this->base);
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

    it('uses the Preference of TokenGuard for a token guard', function (): void {
        $project = tokenGuardPreferenceProject([
            'AuditedTokenGuard' => <<<'PHP'
                use Marko\AuthenticationToken\Guard\TokenGuard;
                use Marko\Core\Attributes\Preference;

                #[Preference(replaces: TokenGuard::class)]
                class AuditedTokenGuard extends TokenGuard {}
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $manager = $this->app->container->get(AuthManager::class);
        $guard = $manager->guard();

        expect($guard)->toBeInstanceOf($project['namespace'] . '\AuditedTokenGuard')
            ->and($guard->getName())->toBe('main')
            ->and($manager->guard('main'))->toBe($guard);
    });
});
