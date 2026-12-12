<?php

declare(strict_types=1);

namespace Marko\AuthenticationToken\Tests\Feature;

use Marko\Authentication\Contracts\AbilityScopedGuardInterface;
use Marko\Authentication\Contracts\GuardInterface;
use Marko\AuthenticationToken\Guard\TokenGuard;
use Marko\Core\Application;
use Marko\Core\Exceptions\PluginException;

/**
 * A project whose vendor/marko/* link to this monorepo, with one app module that binds the token
 * guard's requirements, makes 'token' the default guard, and plugs both GuardInterface and
 * AbilityScopedGuardInterface.
 */
function tokenGuardPluginProject(): string
{
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "TokenGuardPlugin$id";
    $base = sys_get_temp_dir() . "/marko-token-guard-plugin-$id";
    $src = "$base/app/shop/src";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/modules", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir($src, 0755, true);

    foreach (['core', 'routing', 'config', 'clock', 'session', 'authentication', 'authentication-token'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents("$base/config/authentication.php", <<<'PHP'
        <?php

        declare(strict_types=1);

        return [
            'default' => ['guard' => 'token', 'provider' => 'users'],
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
    file_put_contents("$src/GuardNamePlugin.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Authentication\\Contracts\\GuardInterface;
        use Marko\\Core\\Attributes\\After;
        use Marko\\Core\\Attributes\\Plugin;

        #[Plugin(target: GuardInterface::class)]
        class GuardNamePlugin
        {
            #[After]
            public function getName(
                string \$result,
            ): string {
                return \$result . '+plugin';
            }
        }
        PHP);
    file_put_contents("$src/AbilityPlugin.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Authentication\\Contracts\\AbilityScopedGuardInterface;
        use Marko\\Core\\Attributes\\After;
        use Marko\\Core\\Attributes\\Plugin;

        #[Plugin(target: AbilityScopedGuardInterface::class)]
        class AbilityPlugin
        {
            #[After]
            public function hasAbility(
                bool \$result,
            ): bool {
                return \$result;
            }
        }
        PHP);

    return $base;
}

/**
 * Delete a project built by tokenGuardPluginProject(). Symlinks are unlinked, never followed.
 */
function tokenGuardPluginCleanup(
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
            tokenGuardPluginCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('Plugins on GuardInterface and AbilityScopedGuardInterface', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $_ENV['APP_ENV'] = 'production';
        $this->base = null;
    });

    afterEach(function (): void {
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
            tokenGuardPluginCleanup($this->base);
        }
    });

    it('throws when GuardInterface and AbilityScopedGuardInterface both have plugins', function (): void {
        $this->base = tokenGuardPluginProject();
        $container = Application::boot($this->base)->container;

        try {
            $container->get(GuardInterface::class);
            $message = null;
        } catch (PluginException $e) {
            $message = $e->getMessage();
        }

        expect($message)->not->toBeNull()
            ->and($message)->toContain(TokenGuard::class)
            ->toContain(GuardInterface::class)
            ->toContain(AbilityScopedGuardInterface::class);
    });
});
