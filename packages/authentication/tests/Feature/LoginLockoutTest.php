<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Feature\LoginLockout;

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;

/**
 * Build a project with the real session driver and the array cache, whose app module
 * refuses every password and holds a POST login that answers 401 for a refused attempt.
 */
function loginLockoutProject(): string
{
    $base = createIntegrationProject([
        'core',
        'routing',
        'config',
        'clock',
        'session',
        'session-file',
        'cache',
        'cache-array',
        'authentication',
    ]);
    $namespace = 'LoginLockout' . bin2hex(random_bytes(6));

    makeIntegrationDirectory("$base/config");
    makeIntegrationDirectory("$base/storage/sessions");
    makeIntegrationDirectory("$base/app/shop/src");

    file_put_contents(
        "$base/config/authentication.php",
        <<<'PHP'
            <?php

            return [
                'default' => ['guard' => 'main', 'provider' => 'users'],
                'guards' => ['main' => ['driver' => 'session', 'provider' => 'users']],
                'password' => ['bcrypt' => ['cost' => 5]],
                'throttle' => ['max_attempts' => 5],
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
                    UserProviderInterface::class => fn (): UserProviderInterface => new FakeUserProvider(
                        [1 => new FakeAuthenticatable()],
                        fn (): bool => false,
                    ),
                ],
            ];
            PHP,
    );

    file_put_contents(
        "$base/app/shop/src/LoginController.php",
        <<<PHP
            <?php

            declare(strict_types=1);

            namespace $namespace;

            use Marko\\Authentication\\AuthManager;
            use Marko\\Routing\\Attributes\\Post;
            use Marko\\Routing\\Http\\Response;

            readonly class LoginController
            {
                public function __construct(
                    private AuthManager \$authManager,
                ) {}

                #[Post('/login')]
                public function login(): Response
                {
                    if (!\$this->authManager->attempt(['identifier' => 1, 'password' => 'wrong'])) {
                        return new Response('refused', 401);
                    }

                    return new Response('welcome');
                }
            }
            PHP,
    );

    return $base;
}

describe('the login lockout', function (): void {
    beforeEach(function (): void {
        $this->base = loginLockoutProject();
        $this->app = Application::boot($this->base);
    });

    afterEach(function (): void {
        $this->app->shutdown();
        removeIntegrationProject($this->base);
    });

    it('locks a client out after five wrong logins in separate requests with the array cache', function (): void {
        $client = TestClient::forApplication($this->app);
        $statuses = [];

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $statuses[] = $client->post('/login')->status();
        }

        expect($statuses)->toBe([401, 401, 401, 401, 401, 429]);
    });
});
