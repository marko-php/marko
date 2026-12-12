<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Feature;

use Marko\Authentication\Contracts\ChallengeableGuardInterface;
use Marko\Authentication\Contracts\GuardInterface;
use Marko\Core\Application;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Session\Contracts\SessionInterface;
use Marko\Testing\Fake\FakeAuthenticatable;
use Marko\Testing\Fake\FakeUserProvider;

/**
 * A project whose vendor/marko/* link to this monorepo, with one app module that binds a session
 * and a user provider and plugs GuardInterface.
 */
function guardPluginProject(): string
{
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "GuardPlugin$id";
    $base = sys_get_temp_dir() . "/marko-guard-plugin-$id";
    $src = "$base/app/shop/src";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/modules", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir($src, 0755, true);

    foreach (['core', 'routing', 'config', 'clock', 'session', 'authentication'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'require' => ['marko/authentication' => '*'],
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
            ],
            'singletons' => [
                \Marko\Session\Contracts\SessionInterface::class,
            ],
        ];
        PHP);
    file_put_contents("$src/SuffixPlugin.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Authentication\\Contracts\\GuardInterface;
        use Marko\\Core\\Attributes\\After;
        use Marko\\Core\\Attributes\\Plugin;

        #[Plugin(target: GuardInterface::class)]
        class SuffixPlugin
        {
            #[After]
            public function getName(
                string \$result,
            ): string {
                return \$result . '+plugin';
            }
        }
        PHP);

    return $base;
}

/**
 * Delete a project built by guardPluginProject(). Symlinks are unlinked, never followed.
 */
function guardPluginCleanup(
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
            guardPluginCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('A plugin on GuardInterface', function (): void {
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
            guardPluginCleanup($this->base);
        }
    });

    it('runs a plugin on GuardInterface', function (): void {
        $this->base = guardPluginProject();
        $container = Application::boot($this->base)->container;
        $container->get(SessionInterface::class)->start();
        $guard = $container->get(GuardInterface::class);
        $user = new FakeAuthenticatable(id: 7);

        $guard->provider = new FakeUserProvider([7 => $user]);

        expect($guard)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and($guard->getName())->toBe('session+plugin')
            ->and($guard->loginById(7))->toBe($user);
    });

    it('keeps the other interfaces of a plugged guard', function (): void {
        $this->base = guardPluginProject();
        $guard = Application::boot($this->base)->container->get(GuardInterface::class);

        expect($guard)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->toBeInstanceOf(ChallengeableGuardInterface::class);
    });
});
