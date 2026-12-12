<?php

declare(strict_types=1);

namespace Marko\Authorization\Tests\Feature;

use Marko\Authentication\AuthManager;
use Marko\Authorization\AuthorizableInterface;
use Marko\Authorization\Contracts\GateInterface;
use Marko\Core\Application;
use Marko\Testing\Fake\FakeAuthenticatable;
use Marko\Testing\Http\TestClient;

class GateGuardUser extends FakeAuthenticatable implements AuthorizableInterface
{
    public function can(
        string $ability,
        mixed ...$arguments,
    ): bool {
        return false;
    }
}

/**
 * Build a project whose vendor/marko/* link to this monorepo, with one app
 * module (app/shop) in a namespace unique to this project. The module requires
 * marko/authorization, so its boot callback runs after the authorization module.
 *
 * @param list<string> $packages Packages to link
 * @param bool $bindUserProvider Bind UserProviderInterface to a FakeUserProvider
 * @param ?string $boot Body of the app module's boot callback, which receives
 *                      GateInterface $gate; null writes no boot callback
 * @param array<string, string> $classes Class name => class body, written to app/shop/src
 * @return array{base: string, namespace: string}
 */
function gateGuardProject(
    array $packages,
    bool $bindUserProvider,
    ?string $boot = null,
    array $classes = [],
): array {
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "GateGuard$id";
    $base = sys_get_temp_dir() . "/marko-gate-guard-$id";
    $src = "$base/app/shop/src";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/storage/sessions", 0755, true);
    mkdir($src, 0755, true);

    foreach ($packages as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'require' => ['marko/authorization' => '*'],
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));

    $bindings = $bindUserProvider
        ? "'bindings' => [\\Marko\\Authentication\\Contracts\\UserProviderInterface::class => fn (): \\Marko\\Authentication\\Contracts\\UserProviderInterface => new \\Marko\\Testing\\Fake\\FakeUserProvider()],"
        : '';

    $bootEntry = $boot === null
        ? ''
        : "'boot' => function (\\Marko\\Authorization\\Contracts\\GateInterface \$gate): void {\n$boot\n},";

    file_put_contents("$base/app/shop/module.php", <<<PHP
        <?php

        declare(strict_types=1);

        return [
            $bindings
            $bootEntry
        ];
        PHP);

    file_put_contents("$base/config/authentication.php", <<<'PHP'
        <?php

        return [
            'default' => ['guard' => 'session', 'provider' => 'users'],
            'guards' => ['session' => ['driver' => 'session', 'provider' => 'users']],
            'password' => ['bcrypt' => ['cost' => 4]],
        ];
        PHP);

    foreach ($classes as $class => $body) {
        file_put_contents(
            "$src/$class.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n$body\n",
        );
    }

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * @return list<string> The packages a project needs to answer requests
 */
function gateGuardRequestPackages(): array
{
    return [
        'core',
        'routing',
        'config',
        'clock',
        'cache',
        'cache-array',
        'session',
        'session-file',
        'authentication',
        'authorization',
        'encryption',
        'encryption-openssl',
    ];
}

/**
 * Body of a controller with GET /stats guarded by #[Can('view-stats')].
 */
function gateGuardStatsController(): string
{
    return <<<'PHP'
        use Marko\Authorization\Attributes\Can;
        use Marko\Routing\Attributes\Get;
        use Marko\Routing\Http\Response;

        class StatsController
        {
            #[Get('/stats')]
            #[Can('view-stats')]
            public function index(): Response
            {
                return new Response('stats');
            }
        }
        PHP;
}

/**
 * Delete a project built by gateGuardProject(). Symlinks are unlinked, never followed.
 */
function gateGuardCleanup(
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
            gateGuardCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('Gate guard wiring', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->projects = [];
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

        foreach ($this->projects as $project) {
            gateGuardCleanup($project['base']);
        }
    });

    it('can define abilities and register policies without a session driver', function (): void {
        $project = $this->projects[] = gateGuardProject(
            packages: ['core', 'routing', 'config', 'clock', 'session', 'authentication', 'authorization'],
            bindUserProvider: false,
            boot: <<<'PHP'
                $gate->define('view-stats', fn ($user): bool => $user !== null);
                $gate->policy(\stdClass::class, \stdClass::class);
                PHP,
        );

        $app = Application::boot($project['base']);

        try {
            expect($app->container->get(GateInterface::class))->toBeInstanceOf(GateInterface::class)
                ->and($app->container->resolvedInstances(AuthManager::class))->toBeEmpty();
        } finally {
            $app->shutdown();
        }
    });

    it('honours actingAs() when a boot callback injected the Gate', function (): void {
        $project = $this->projects[] = gateGuardProject(
            packages: gateGuardRequestPackages(),
            bindUserProvider: true,
            boot: '$gate->define(\'view-stats\', fn ($user): bool => $user !== null);',
            classes: ['StatsController' => gateGuardStatsController()],
        );

        $response = TestClient::boot($project['base'])
            ->actingAs(new GateGuardUser())
            ->get('/stats');

        expect($response->status())->toBe(200);
    });

    it('honours actingAs() after an earlier guest request to a Can route', function (): void {
        $project = $this->projects[] = gateGuardProject(
            packages: gateGuardRequestPackages(),
            bindUserProvider: true,
            classes: [
                'StatsController' => gateGuardStatsController(),
                'SignedInHook' => <<<'PHP'
                    use Marko\Authorization\AuthorizableInterface;
                    use Marko\Authorization\Attributes\GateHook;
                    use Marko\Authorization\Contracts\GateHookInterface;

                    #[GateHook]
                    class SignedInHook implements GateHookInterface
                    {
                        public function before(
                            ?AuthorizableInterface $user,
                            string $ability,
                            array $arguments,
                        ): ?bool {
                            return $user !== null;
                        }
                    }
                    PHP,
            ],
        );

        $client = TestClient::boot($project['base']);
        $guestStatus = $client->getJson('/stats')->status();
        $signedInStatus = $client->actingAs(new GateGuardUser())->get('/stats')->status();

        expect($guestStatus)->toBe(401)
            ->and($signedInStatus)->toBe(200);
    });

    it('builds neither the Gate nor the guard for a route without #[Can]', function (): void {
        $project = $this->projects[] = gateGuardProject(
            packages: gateGuardRequestPackages(),
            bindUserProvider: true,
            classes: [
                'HomeController' => <<<'PHP'
                    use Marko\Routing\Attributes\Get;
                    use Marko\Routing\Http\Response;

                    class HomeController
                    {
                        #[Get('/home')]
                        public function index(): Response
                        {
                            return new Response('home');
                        }
                    }
                    PHP,
            ],
        );

        $client = TestClient::boot($project['base']);
        $container = $client->application()->container;
        $status = $client->get('/home')->status();

        expect($status)->toBe(200)
            ->and($container->resolvedInstances(AuthManager::class))->toBeEmpty()
            ->and($container->resolvedInstances(GateInterface::class))->toBeEmpty();
    });
});
