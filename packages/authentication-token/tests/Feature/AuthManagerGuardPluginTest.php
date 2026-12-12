<?php

declare(strict_types=1);

namespace Marko\AuthenticationToken\Tests\Feature;

use Marko\Authentication\AuthManager;
use Marko\Authentication\Contracts\AbilityScopedGuardInterface;
use Marko\Authentication\Contracts\ChallengeableGuardInterface;
use Marko\AuthenticationToken\Http\CurrentRequest;
use Marko\Core\Application;
use Marko\Routing\Http\Request;
use Marko\Session\Contracts\SessionInterface;

/**
 * A project whose vendor/marko/* link to this monorepo, with one app module that binds what both
 * guard drivers need, a session guard 'web' and a token guard 'api', and one plugin on
 * GuardInterface.
 */
function authManagerGuardPluginProject(): string
{
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "AuthManagerGuardPlugin$id";
    $base = sys_get_temp_dir() . "/marko-auth-manager-guard-plugin-$id";
    $src = "$base/app/shop/src";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir($src, 0755, true);

    foreach (['core', 'routing', 'config', 'clock', 'session', 'authentication', 'authentication-token'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents("$base/config/authentication.php", <<<'PHP'
        <?php

        declare(strict_types=1);

        return [
            'default' => ['guard' => 'web', 'provider' => 'users'],
            'guards' => [
                'web' => ['driver' => 'session', 'provider' => 'users'],
                'api' => ['driver' => 'token', 'provider' => 'users'],
            ],
        ];
        PHP);
    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'require' => ['marko/authentication-token' => '*'],
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));
    file_put_contents("$base/app/shop/module.php", <<<'PHP'
        <?php

        declare(strict_types=1);

        return [
            'bindings' => [
                \Marko\Session\Contracts\SessionInterface::class => \Marko\Testing\Fake\FakeSession::class,
                \Marko\Authentication\Contracts\UserProviderInterface::class => \Marko\Testing\Fake\FakeUserProvider::class,
                \Marko\AuthenticationToken\Contracts\TokenRepositoryInterface::class => \Marko\AuthenticationToken\Tests\Fixtures\InMemoryTokenRepository::class,
                \Marko\Core\Event\EventDispatcherInterface::class => \Marko\Testing\Fake\FakeEventDispatcher::class,
                \Marko\Database\Config\DatabaseTimezoneConfig::class => fn () => \Marko\Database\Config\DatabaseTimezoneConfig::fromName('UTC'),
            ],
            'singletons' => [
                \Marko\Session\Contracts\SessionInterface::class,
            ],
        ];
        PHP);
    file_put_contents("$src/GuardIdPlugin.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Authentication\\Contracts\\GuardInterface;
        use Marko\\Core\\Attributes\\After;
        use Marko\\Core\\Attributes\\Plugin;

        #[Plugin(target: GuardInterface::class)]
        class GuardIdPlugin
        {
            #[After]
            public function id(
                int|string|null \$result,
            ): string {
                return 'plugged';
            }
        }
        PHP);

    return $base;
}

/**
 * Delete a project built by authManagerGuardPluginProject(). Symlinks are unlinked, never followed.
 */
function authManagerGuardPluginCleanup(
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
            authManagerGuardPluginCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('Plugins on the guards AuthManager builds', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $_ENV['APP_ENV'] = 'production';
        $this->base = null;
        $this->app = null;
    });

    afterEach(function (): void {
        $this->app?->shutdown();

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

        if ($this->base !== null) {
            authManagerGuardPluginCleanup($this->base);
        }
    });

    it('runs a plugin on GuardInterface for the guards that AuthManager builds', function (): void {
        $this->base = authManagerGuardPluginProject();
        $this->app = Application::boot($this->base);

        // This app has no SessionMiddleware, so arm the session the session guard reads
        $this->app->container->get(SessionInterface::class)->arm();
        // Likewise there is no request, so give the token guard one
        $this->app->container->get(CurrentRequest::class)->set(new Request());
        $manager = $this->app->container->get(AuthManager::class);

        expect($manager->guard('web')->id())->toBe('plugged')
            ->and($manager->guard('api')->id())->toBe('plugged')
            ->and($manager->guard('web'))->toBeInstanceOf(ChallengeableGuardInterface::class)
            ->and($manager->guard('api'))->toBeInstanceOf(AbilityScopedGuardInterface::class);
    });
});
