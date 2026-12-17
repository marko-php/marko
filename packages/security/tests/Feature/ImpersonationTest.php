<?php

declare(strict_types=1);

namespace Marko\Security\Tests\Feature\Impersonation;

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;

const IMPERSONATION_ENV_KEYS = [
    'APP_ENV',
    'MARKO_ENV',
    'DISCOVERY_CACHE_ENABLED',
    'DISCOVERY_CACHE_PATH',
    'ENCRYPTION_KEY',
];

const IMPERSONATION_SESSION_COOKIE = 'marko_session';

/**
 * Build a project whose vendor/marko/* link to this monorepo, with the real session
 * driver, the CSRF middleware and the observers of marko/security. The app module has
 * two users and one route per step of the flow: the guard is reached through AuthManager,
 * the way an app reaches it. Returns the project's base path.
 */
function impersonationProject(): string
{
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-security-impersonation-' . bin2hex(random_bytes(6));
    $namespace = 'SecurityImpersonation' . bin2hex(random_bytes(6));
    $packages = [
        'core',
        'clock',
        'config',
        'routing',
        'session',
        'session-file',
        'cache',
        'cache-array',
        'ratelimiter',
        'validation',
        'authentication',
        'security',
    ];

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/storage/sessions", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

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
        <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\Authentication\Contracts\UserProviderInterface;
            use Marko\Testing\Fake\FakeAuthenticatable;
            use Marko\Testing\Fake\FakeUserProvider;

            return [
                'bindings' => [
                    UserProviderInterface::class => fn (): UserProviderInterface => new FakeUserProvider([
                        1 => new FakeAuthenticatable(id: 1),
                        2 => new FakeAuthenticatable(id: 2),
                    ]),
                ],
            ];
            PHP,
    );
    file_put_contents("$base/app/shop/src/AccountController.php", impersonationController($namespace));

    return $base;
}

function impersonationController(
    string $namespace,
): string {
    return <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Authentication\\AuthManager;
        use Marko\\Authentication\\Contracts\\PasswordConfirmationInterface;
        use Marko\\Authentication\\Contracts\\UserProviderInterface;
        use Marko\\Routing\\Attributes\\Get;
        use Marko\\Routing\\Attributes\\Post;
        use Marko\\Routing\\Http\\Response;
        use Marko\\Security\\Contracts\\CsrfTokenManagerInterface;

        readonly class AccountController
        {
            public function __construct(
                private AuthManager \$authManager,
                private UserProviderInterface \$userProvider,
                private PasswordConfirmationInterface \$passwordConfirmation,
                private CsrfTokenManagerInterface \$csrfTokenManager,
            ) {}

            #[Get('/whoami')]
            public function whoami(): Response
            {
                \$guard = \$this->authManager->impersonationGuard();

                return new Response(json_encode([
                    'user' => \$guard->user()?->getAuthIdentifier(),
                    'impersonator' => \$guard->impersonator()?->getAuthIdentifier(),
                    'impersonating' => \$guard->isImpersonating(),
                    'confirmed' => \$this->passwordConfirmation->isRecentlyConfirmed(),
                    'token' => \$this->csrfTokenManager->get(),
                ], JSON_THROW_ON_ERROR));
            }

            #[Post('/sign-in')]
            public function signIn(): Response
            {
                \$this->authManager->guard()->loginById(1);

                return new Response('signed in');
            }

            #[Post('/confirm')]
            public function confirm(): Response
            {
                \$this->passwordConfirmation->markConfirmed();

                return new Response('confirmed');
            }

            #[Post('/impersonate')]
            public function impersonate(): Response
            {
                \$this->authManager->impersonationGuard()->impersonate(\$this->userProvider->retrieveById(2));

                return new Response('impersonating');
            }

            #[Post('/stop')]
            public function stop(): Response
            {
                \$this->authManager->impersonationGuard()->stopImpersonating();

                return new Response('stopped');
            }

            #[Post('/sign-out')]
            public function signOut(): Response
            {
                \$this->authManager->guard()->logout();

                return new Response('signed out');
            }
        }
        PHP;
}

/**
 * Delete a project built by impersonationProject(). Symlinks are unlinked, never followed.
 */
function impersonationCleanup(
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
            impersonationCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * What the app answers to /whoami for this client.
 *
 * @return array{user: int|null, impersonator: int|null, impersonating: bool, confirmed: bool, token: string}
 */
function impersonationWhoami(
    TestClient $client,
): array {
    return json_decode($client->get('/whoami')->body(), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * A POST that carries the CSRF token the client was last given, and what the app answers.
 */
function impersonationPost(
    TestClient $client,
    string $path,
    string $token,
): int {
    return $client->post($path, ['_token' => $token])->status();
}

/**
 * What /whoami answers to a browser that still holds only this session cookie.
 *
 * @return array{user: int|null, impersonator: int|null, impersonating: bool, confirmed: bool, token: string}
 */
function impersonationWhoamiWithCookie(
    Application $app,
    string $sessionCookie,
): array {
    return impersonationWhoami(
        TestClient::forApplication($app)->withCookie(IMPERSONATION_SESSION_COOKIE, $sessionCookie),
    );
}

describe('impersonation in a booted app', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (IMPERSONATION_ENV_KEYS as $key) {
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
            impersonationCleanup($this->base);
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

    it('impersonates a user over several requests and returns to the administrator', function (): void {
        $this->base = impersonationProject();
        $this->app = Application::boot($this->base);
        $client = TestClient::forApplication($this->app);

        // The administrator signs in and confirms the password.
        $token = impersonationWhoami($client)['token'];
        impersonationPost($client, '/sign-in', $token);
        $administrator = impersonationWhoami($client);
        impersonationPost($client, '/confirm', $administrator['token']);
        $administratorCookie = $client->cookies()[IMPERSONATION_SESSION_COOKIE];
        $administratorToken = $administrator['token'];

        expect($administrator['user'])->toBe(1)
            ->and(impersonationWhoami($client)['confirmed'])->toBeTrue();

        // Start: the next request is the target, with nothing of the administrator's left.
        impersonationPost($client, '/impersonate', $administratorToken);
        $target = impersonationWhoami($client);
        $targetCookie = $client->cookies()[IMPERSONATION_SESSION_COOKIE];

        expect($target['user'])->toBe(2)
            ->and($target['impersonator'])->toBe(1)
            ->and($target['impersonating'])->toBeTrue()
            ->and($target['confirmed'])->toBeFalse()
            ->and($target['token'])->not->toBe($administratorToken)
            ->and($targetCookie)->not->toBe($administratorCookie)
            ->and(impersonationWhoamiWithCookie($this->app, $administratorCookie)['user'])->toBeNull()
            ->and(impersonationPost($client, '/confirm', $administratorToken))->toBe(419);

        // The target confirms as themselves.
        impersonationPost($client, '/confirm', $target['token']);

        expect(impersonationWhoami($client)['confirmed'])->toBeTrue();

        // Stop: the next request is the administrator again, with nothing of the target's left.
        impersonationPost($client, '/stop', $target['token']);
        $returned = impersonationWhoami($client);
        $returnedCookie = $client->cookies()[IMPERSONATION_SESSION_COOKIE];

        expect($returned['user'])->toBe(1)
            ->and($returned['impersonator'])->toBeNull()
            ->and($returned['impersonating'])->toBeFalse()
            ->and($returned['confirmed'])->toBeFalse()
            ->and($returned['token'])->not->toBe($target['token'])
            ->and($returnedCookie)->not->toBe($targetCookie)
            ->and(impersonationWhoamiWithCookie($this->app, $targetCookie)['user'])->toBeNull()
            ->and(impersonationPost($client, '/confirm', $target['token']))->toBe(419);

        // Start again and sign out: both identities are gone.
        impersonationPost($client, '/impersonate', $returned['token']);
        $again = impersonationWhoami($client);
        $againCookie = $client->cookies()[IMPERSONATION_SESSION_COOKIE];
        impersonationPost($client, '/sign-out', $again['token']);
        $afterSignOut = impersonationWhoami($client);

        expect($again['user'])->toBe(2)
            ->and($afterSignOut['user'])->toBeNull()
            ->and($afterSignOut['impersonator'])->toBeNull()
            ->and($afterSignOut['impersonating'])->toBeFalse()
            ->and($afterSignOut['confirmed'])->toBeFalse()
            ->and(impersonationWhoamiWithCookie($this->app, $againCookie)['user'])->toBeNull();
    });
});
