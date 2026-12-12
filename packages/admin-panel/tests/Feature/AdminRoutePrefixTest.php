<?php

declare(strict_types=1);

namespace Marko\AdminPanel\Tests\Feature\AdminRoutePrefix;

use ErrorException;
use Marko\AdminAuth\Entity\AdminUser;
use Marko\AdminAuth\Http\AdminIntendedUrl;
use Marko\AdminAuth\Repository\AdminUserRepositoryInterface;
use Marko\AdminPanel\Controller\DashboardController;
use Marko\AdminPanel\Controller\LoginController;
use Marko\Authentication\Contracts\PasswordHasherInterface;
use Marko\Authentication\Http\IntendedUrl;
use Marko\Core\Application;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Routing\RouteCollection;
use Marko\Routing\RouteDefinition;
use Marko\Testing\Http\TestClient;
use Marko\Testing\Http\TestResponse;
use Marko\View\ViewInterface;
use RuntimeException;
use Throwable;
use Twig\Error\RuntimeError;

const PREFIX_BASE_PACKAGES = [
    'admin',
    'admin-auth',
    'admin-panel',
    'authentication',
    'cache',
    'cache-array',
    'clock',
    'config',
    'core',
    'database',
    'database-sqlite',
    'encryption',
    'encryption-openssl',
    'hashing',
    'ratelimiter',
    'routing',
    'security',
    'session',
    'session-file',
    'validation',
    'view',
];

const PREFIX_ENGINES = [
    'latte' => [['view-latte', 'admin-panel-latte']],
    'twig' => [['view-twig', 'admin-panel-twig']],
];

/**
 * A project in a temp folder with the admin packages symlinked in, an SQLite file inside it
 * and an app module whose controller follows the configured prefix and returns the CSRF token.
 *
 * @param array<string> $enginePackages
 * @param string|null $routePrefix written to config/admin.php with the name; null leaves the file out
 * @return array{base: string}
 */
function prefixProject(
    array $enginePackages,
    ?string $routePrefix = null,
): array {
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "PrefixTokens$id";
    $base = sys_get_temp_dir() . "/marko-admin-route-prefix-$id";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/tokens/src", 0755, true);

    foreach ([...PREFIX_BASE_PACKAGES, ...$enginePackages] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/database.php",
        '<?php return ' . var_export(['driver' => 'sqlite', 'database' => "$base/admin.sqlite"], true) . ';',
    );
    file_put_contents(
        "$base/config/encryption.php",
        '<?php return ' . var_export(['key' => base64_encode(random_bytes(32))], true) . ';',
    );
    file_put_contents(
        "$base/config/hashing.php",
        '<?php return ' . var_export(['default' => 'bcrypt', 'hashers' => ['bcrypt' => ['cost' => 4]]], true) . ';',
    );

    if ($routePrefix !== null) {
        file_put_contents(
            "$base/config/admin.php",
            '<?php return ' . var_export(['route_prefix' => $routePrefix, 'name' => 'My Admin'], true) . ';',
        );
    }

    file_put_contents("$base/app/tokens/composer.json", json_encode([
        'name' => 'app/tokens',
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));
    file_put_contents("$base/app/tokens/src/TokenController.php", prefixTokenController($namespace));

    return ['base' => $base];
}

function prefixTokenController(
    string $namespace,
): string {
    return <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Routing\\Attributes\\Get;
        use Marko\\Routing\\Attributes\\RoutePrefix;
        use Marko\\Routing\\Http\\Response;
        use Marko\\Security\\Contracts\\CsrfTokenManagerInterface;

        #[RoutePrefix(config: 'admin.route_prefix')]
        readonly class TokenController
        {
            public function __construct(
                private CsrfTokenManagerInterface \$csrfTokenManager,
            ) {}

            #[Get(path: '/csrf-token')]
            public function show(): Response
            {
                return new Response(\$this->csrfTokenManager->get());
            }
        }

        PHP;
}

function prefixCleanup(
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
            prefixCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Request the Location a response redirects to.
 */
function prefixFollow(
    TestClient $client,
    TestResponse $response,
): TestResponse {
    return $client->get((string) $response->header('Location'));
}

/**
 * Run a console command through the booted application's real CommandRunner.
 *
 * @param array<string> $arguments
 * @throws RuntimeException when the command exits with a non-zero code
 */
function prefixRunCommand(
    Application $app,
    string $command,
    array $arguments = [],
): void {
    $stream = fopen('php://memory', 'w+');

    try {
        $exitCode = $app->commandRunner->run(
            $command,
            new Input(['marko', $command, ...$arguments]),
            new Output($stream),
        );
        rewind($stream);
        $output = (string) stream_get_contents($stream);
    } finally {
        fclose($stream);
    }

    if ($exitCode !== 0) {
        throw new RuntimeException("$command failed:\n$output");
    }
}

/**
 * Boot the project live and compile the discovery cache with the real discovery:cache command.
 */
function prefixCompileDiscoveryCache(
    string $base,
): void {
    $app = new Application(vendorPath: "$base/vendor", modulesPath: "$base/modules", appPath: "$base/app");

    try {
        $app->initialize(false);
        prefixRunCommand($app, 'discovery:cache');
    } finally {
        $app->shutdown();
    }
}

/**
 * Migrate the project's database and save an admin who can log in with the returned password.
 */
function prefixCreateAdmin(
    TestClient $client,
): string {
    $app = $client->application();
    $password = 'correct horse';

    prefixRunCommand($app, 'db:migrate', ['--generate', '--no-interaction']);

    $admin = new AdminUser();
    $admin->email = 'ada@example.com';
    $admin->password = $app->container->get(PasswordHasherInterface::class)->hash($password);
    $admin->name = 'Ada';
    $app->container->get(AdminUserRepositoryInterface::class)->save($admin);

    return $password;
}

function prefixFormToken(
    string $page,
): string {
    preg_match('/name="_token" value="([^"]+)"/', $page, $matches);

    return html_entity_decode($matches[1] ?? '');
}

beforeEach(function (): void {
    $this->projects = [];
    $this->savedEnv = [];

    foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
        $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
        unset($_ENV[$key]);
        putenv($key);
    }

    $_ENV['APP_ENV'] = 'production';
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

    foreach ($this->projects as $base) {
        prefixCleanup($base);
    }
});

it(
    'follows the guest redirect from the configured prefix to a page that answers 200',
    function (array $enginePackages): void {
        $project = prefixProject($enginePackages, '/backoffice');
        $this->projects[] = $project['base'];
        $client = TestClient::boot($project['base']);

        $guest = $client->get('/backoffice');
        $login = prefixFollow($client, $guest);

        expect($guest->status())->toBe(302)
            ->and($guest->header('Location'))->toBe('/backoffice/login')
            ->and($login->status())->toBe(200)
            ->and($login->body())->toContain('Admin Login');
    },
)->with(PREFIX_ENGINES);

it('serves the login form under the configured prefix', function (array $enginePackages): void {
    $project = prefixProject($enginePackages, '/backoffice');
    $this->projects[] = $project['base'];

    $login = TestClient::boot($project['base'])->get('/backoffice/login');

    expect($login->status())->toBe(200)
        ->and($login->body())->toContain('action="/backoffice/login"');
})->with(PREFIX_ENGINES);

it('logs in and out under the configured prefix', function (array $enginePackages): void {
    $project = prefixProject($enginePackages, '/backoffice');
    $this->projects[] = $project['base'];
    $client = TestClient::boot($project['base']);
    $password = prefixCreateAdmin($client);

    $tokenPage = $client->get('/backoffice/csrf-token');

    expect($tokenPage->status())->toBe(200);

    $form = $client->get('/backoffice/login');
    $posted = $client->post('/backoffice/login', [
        '_token' => prefixFormToken($form->body()),
        'email' => 'ada@example.com',
        'password' => $password,
    ]);
    $dashboard = prefixFollow($client, $posted);
    $loggedOut = $client->post('/backoffice/logout', [
        '_token' => $client->get('/backoffice/csrf-token')->body(),
    ]);
    $guest = $client->get('/backoffice');

    expect($form->status())->toBe(200)
        ->and($posted->status())->toBe(302)
        ->and($posted->header('Location'))->toBe('/backoffice')
        ->and($dashboard->status())->toBe(200)
        ->and($dashboard->body())->toContain('Dashboard')
        ->and($loggedOut->status())->toBe(302)
        ->and($loggedOut->header('Location'))->toBe('/backoffice/login')
        ->and($guest->status())->toBe(302)
        ->and($guest->header('Location'))->toBe('/backoffice/login');
})->with(PREFIX_ENGINES);

it('answers 404 on /admin when another prefix is configured', function (array $enginePackages): void {
    $project = prefixProject($enginePackages, '/backoffice');
    $this->projects[] = $project['base'];
    $client = TestClient::boot($project['base']);

    $statuses = [
        $client->get('/admin')->status(),
        $client->get('/admin/login')->status(),
        $client->post('/admin/login')->status(),
        $client->post('/admin/logout')->status(),
    ];

    expect($statuses)->toBe([404, 404, 404, 404]);
})->with(PREFIX_ENGINES);

it(
    'follows the guest redirect when the configured prefix has a trailing slash',
    function (array $enginePackages): void {
        $project = prefixProject($enginePackages, '/backoffice/');
        $this->projects[] = $project['base'];
        $client = TestClient::boot($project['base']);

        $guest = $client->get('/backoffice');
        $login = prefixFollow($client, $guest);

        expect($guest->status())->toBe(302)
            ->and($guest->header('Location'))->toBe('/backoffice/login')
            ->and($login->status())->toBe(200)
            ->and($login->body())->toContain('action="/backoffice/login"');
    },
)->with(PREFIX_ENGINES);

it('works from the discovery cache with a configured prefix', function (array $enginePackages): void {
    $project = prefixProject($enginePackages, '/backoffice');
    $this->projects[] = $project['base'];
    prefixCompileDiscoveryCache($project['base']);

    $client = TestClient::boot($project['base']);
    $isCached = $client->application()->container->get(CachedDiscovery::class)->isCached();
    $guest = $client->get('/backoffice');
    $login = prefixFollow($client, $guest);

    expect($isCached)->toBeTrue()
        ->and($guest->status())->toBe(302)
        ->and($guest->header('Location'))->toBe('/backoffice/login')
        ->and($login->status())->toBe(200)
        ->and($client->get('/admin')->status())->toBe(404);
})->with(PREFIX_ENGINES);

it('keeps every default URL when the prefix is not changed', function (array $enginePackages): void {
    $project = prefixProject($enginePackages);
    $this->projects[] = $project['base'];
    $client = TestClient::boot($project['base']);

    $routes = array_filter(
        $client->application()->container->get(RouteCollection::class)->all(),
        fn (RouteDefinition $route): bool => in_array(
            $route->controller,
            [LoginController::class, DashboardController::class],
            true,
        ),
    );
    $urls = array_map(fn (RouteDefinition $route): string => "$route->method $route->path", $routes);
    sort($urls);
    $guest = $client->get('/admin');
    $login = prefixFollow($client, $guest);

    expect($urls)->toBe(['GET /admin', 'GET /admin/login', 'POST /admin/login', 'POST /admin/logout'])
        ->and($guest->status())->toBe(302)
        ->and($guest->header('Location'))->toBe('/admin/login')
        ->and($login->status())->toBe(200);
})->with(PREFIX_ENGINES);

it('fails to render the login form without a login URL', function (array $enginePackages, string $error): void {
    $project = prefixProject($enginePackages);
    $this->projects[] = $project['base'];
    $view = TestClient::boot($project['base'])->application()->container->get(ViewInterface::class);

    set_error_handler(
        function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        },
    );

    try {
        $view->renderToString('admin-panel::auth/login', ['csrfToken' => 'token']);
        $thrown = null;
    } catch (Throwable $exception) {
        $thrown = $exception;
    } finally {
        restore_error_handler();
    }

    expect($thrown)->toBeInstanceOf($error)
        ->and($thrown?->getMessage())->toContain('loginUrl');
})->with([
    'latte' => [['view-latte', 'admin-panel-latte'], ErrorException::class],
    'twig' => [['view-twig', 'admin-panel-twig'], RuntimeError::class],
]);

it('returns the admin to the path and query they asked for after logging in', function (array $enginePackages): void {
    $project = prefixProject($enginePackages, '/backoffice');
    $this->projects[] = $project['base'];
    $client = TestClient::boot($project['base'])->withHeader('Accept', 'text/html');
    $password = prefixCreateAdmin($client);

    $guest = $client->get('/backoffice?page=2');
    $form = prefixFollow($client, $guest);
    $posted = $client->post('/backoffice/login', [
        '_token' => prefixFormToken($form->body()),
        'email' => 'ada@example.com',
        'password' => $password,
    ]);
    $page = prefixFollow($client, $posted);
    $again = $client->get('/backoffice/login');

    expect($guest->status())->toBe(302)
        ->and($guest->header('Location'))->toBe('/backoffice/login')
        ->and($posted->status())->toBe(302)
        ->and($posted->header('Location'))->toBe('/backoffice?page=2')
        ->and($page->status())->toBe(200)
        ->and($again->header('Location'))->toBe('/backoffice');
})->with(PREFIX_ENGINES);

it('keeps the page an admin asked for out of the frontend intended URL', function (array $enginePackages): void {
    $project = prefixProject($enginePackages, '/backoffice');
    $this->projects[] = $project['base'];
    $client = TestClient::boot($project['base'])->withHeader('Accept', 'text/html');

    $guest = $client->get('/backoffice?page=2');

    expect($guest->status())->toBe(302);

    $guest->assertSessionHas(AdminIntendedUrl::SESSION_KEY, '/backoffice?page=2')
        ->assertSessionMissing(IntendedUrl::SESSION_KEY);
})->with(PREFIX_ENGINES);
