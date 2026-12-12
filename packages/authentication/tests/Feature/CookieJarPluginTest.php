<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Feature;

use Marko\Core\Application;
use Marko\Routing\Http\Cookie;
use Marko\Testing\Http\TestClient;

/**
 * A project whose vendor/marko/* link to this monorepo, with one app module that plugs
 * CookieJarInterface and a controller that uses the jar.
 */
function cookieJarPluginProject(): string
{
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "CookieJarPlugin$id";
    $base = sys_get_temp_dir() . "/marko-cookie-jar-plugin-$id";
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

        use Marko\\Authentication\\Contracts\\CookieJarInterface;
        use Marko\\Core\\Attributes\\After;
        use Marko\\Core\\Attributes\\Plugin;

        #[Plugin(target: CookieJarInterface::class)]
        class SuffixPlugin
        {
            #[After]
            public function get(
                ?string \$result,
            ): ?string {
                return \$result === null ? null : \$result . '+plugin';
            }
        }
        PHP);
    file_put_contents("$src/HomeController.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Authentication\\Contracts\\CookieJarInterface;
        use Marko\\Routing\\Attributes\\Get;
        use Marko\\Routing\\Http\\Response;

        class HomeController
        {
            public function __construct(
                private CookieJarInterface \$cookieJar,
            ) {}

            #[Get('/')]
            public function index(): Response
            {
                \$this->cookieJar->set('seen', 'yes');

                return new Response((string) \$this->cookieJar->get('seen'));
            }
        }
        PHP);

    return $base;
}

/**
 * Delete a project built by cookieJarPluginProject(). Symlinks are unlinked, never followed.
 */
function cookieJarPluginCleanup(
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
            cookieJarPluginCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('A plugin on CookieJarInterface', function (): void {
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
            cookieJarPluginCleanup($this->base);
        }
    });

    it('serves a route when a plugin targets CookieJarInterface', function (): void {
        $this->base = cookieJarPluginProject();

        $response = TestClient::forApplication(Application::boot($this->base))->get('/');

        expect($response->status())->toBe(200)
            ->and(array_map(
                fn (Cookie $cookie): string => $cookie->name(),
                $response->response()->cookies(),
            ))->toContain('seen');
    });

    it('runs a CookieJarInterface plugin once per call', function (): void {
        $this->base = cookieJarPluginProject();

        $response = TestClient::forApplication(Application::boot($this->base))->get('/');

        expect($response->body())->toBe('yes+plugin');
    });
});
