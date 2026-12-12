<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Feature\IntendedUrlLogin;

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with the real session
 * driver, SessionMiddleware and the shipped auth middleware. The app module holds a page
 * behind AuthMiddleware, a page behind GuestMiddleware and a POST login that returns the
 * user to the remembered URL. Returns the project's base path.
 */
function intendedUrlProject(
    string $redirects = '',
    string $arguments = '',
): string {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-intended-url-' . bin2hex(random_bytes(6));
    $namespace = 'IntendedUrlLogin' . bin2hex(random_bytes(6));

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
    ];

    foreach ($packages as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/authentication.php",
        <<<PHP
            <?php

            return [
                'default' => ['guard' => 'main', 'provider' => 'users'],
                'guards' => ['main' => ['driver' => 'session', 'provider' => 'users']],
                'password' => ['bcrypt' => ['cost' => 5]],
                $redirects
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

            use Marko\Authentication\Contracts\UserProviderInterface;
            use Marko\Authentication\Middleware\AuthMiddleware;
            use Marko\Testing\Fake\FakeAuthenticatable;
            use Marko\Testing\Fake\FakeUserProvider;

            return [
                'bindings' => [
                    UserProviderInterface::class => fn (): UserProviderInterface => new FakeUserProvider([
                        1 => new FakeAuthenticatable(),
                    ]),
                ],
                'arguments' => [
                    AuthMiddleware::class => [$arguments],
                ],
            ];
            PHP,
    );

    file_put_contents(
        "$base/app/shop/src/ShopController.php",
        <<<PHP
            <?php

            declare(strict_types=1);

            namespace $namespace;

            use Marko\\Authentication\\AuthManager;
            use Marko\\Authentication\\Contracts\\IntendedUrlInterface;
            use Marko\\Authentication\\Middleware\\AuthMiddleware;
            use Marko\\Authentication\\Middleware\\GuestMiddleware;
            use Marko\\Routing\\Attributes\\Get;
            use Marko\\Routing\\Attributes\\Middleware;
            use Marko\\Routing\\Attributes\\Post;
            use Marko\\Routing\\Http\\Response;

            readonly class ShopController
            {
                public function __construct(
                    private AuthManager \$authManager,
                    private IntendedUrlInterface \$intendedUrl,
                ) {}

                #[Get('/orders')]
                #[Middleware(AuthMiddleware::class)]
                public function orders(): Response
                {
                    return new Response('orders');
                }

                #[Get('/guest-only')]
                #[Middleware(GuestMiddleware::class)]
                public function guestOnly(): Response
                {
                    return new Response('guest page');
                }

                #[Post('/sign-in')]
                public function signIn(): Response
                {
                    \$this->authManager->guard()->loginById(1);

                    return Response::redirect(\$this->intendedUrl->pull('/home'));
                }
            }
            PHP,
    );

    return $base;
}

/**
 * Delete a project built by intendedUrlProject(). Symlinks are unlinked, never followed.
 */
function intendedUrlCleanup(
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
            intendedUrlCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('the intended URL after a login redirect', function (): void {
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
            intendedUrlCleanup($this->base);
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

    it('returns the visitor to the path and query they asked for after logging in', function (): void {
        $this->base = intendedUrlProject();
        $this->app = Application::boot($this->base);
        $client = TestClient::forApplication($this->app);

        $client->get('/orders', ['page' => '2'], ['Accept' => 'text/html'])->assertRedirect('/login');

        $client->post('/sign-in', headers: ['Accept' => 'text/html'])->assertRedirect('/orders?page=2');
    });

    it('redirects guests to the configured login page', function (): void {
        $this->base = intendedUrlProject("'redirects' => ['login' => '/sign-in', 'home' => '/account'],");
        $this->app = Application::boot($this->base);

        TestClient::forApplication($this->app)
            ->get('/orders', headers: ['Accept' => 'text/html'])
            ->assertRedirect('/sign-in');
    });

    it('redirects signed-in users away from a guest page to the configured home page', function (): void {
        $this->base = intendedUrlProject("'redirects' => ['login' => '/sign-in', 'home' => '/account'],");
        $this->app = Application::boot($this->base);
        $client = TestClient::forApplication($this->app);

        $client->get('/guest-only', headers: ['Accept' => 'text/html'])->assertOk();
        $client->post('/sign-in', headers: ['Accept' => 'text/html']);

        $client->get('/guest-only', headers: ['Accept' => 'text/html'])->assertRedirect('/account');
    });

    it('answers 401 when an app module sets redirectTo to null', function (): void {
        $this->base = intendedUrlProject(arguments: "'redirectTo' => null");
        $this->app = Application::boot($this->base);

        TestClient::forApplication($this->app)
            ->get('/orders', headers: ['Accept' => 'text/html'])
            ->assertUnauthorized();
    });

    it('redirects without remembering when an app module sets intendedUrl to null', function (): void {
        $this->base = intendedUrlProject(arguments: "'intendedUrl' => null");
        $this->app = Application::boot($this->base);
        $client = TestClient::forApplication($this->app);

        $client->get('/orders', ['page' => '2'], ['Accept' => 'text/html'])->assertRedirect('/login');

        $client->post('/sign-in', headers: ['Accept' => 'text/html'])->assertRedirect('/home');
    });
});
