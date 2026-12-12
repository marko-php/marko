<?php

declare(strict_types=1);

namespace Marko\AdminApi\Tests\Feature\AdminApiRoutePrefix;

use Marko\AdminApi\Controller\MeController;
use Marko\AdminApi\Controller\SectionController;
use Marko\AdminAuth\Entity\AdminUser;
use Marko\AdminAuth\Entity\Role;
use Marko\Core\Application;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Routing\RouteCollection;
use Marko\Routing\RouteDefinition;
use Marko\Testing\Http\TestClient;
use RuntimeException;

const API_PREFIX_PACKAGES = [
    'admin',
    'admin-api',
    'admin-auth',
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
    'ratelimiter',
    'routing',
    'security',
    'session',
    'session-file',
    'validation',
];

const API_PREFIX_PATHS = ['/me', '/sections', '/sections/notes'];

/**
 * A project in a temp folder with the admin API packages symlinked in and one app module with
 * a section without menu items, which every admin user can see.
 *
 * @param string $adminConfig PHP array body for config/admin.php, or '' to leave the file out
 */
function apiPrefixProject(
    string $adminConfig = '',
): string {
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $base = sys_get_temp_dir() . "/marko-admin-api-prefix-$id";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/notes/src", 0755, true);

    foreach (API_PREFIX_PACKAGES as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/database.php",
        "<?php\n\nreturn ['driver' => 'sqlite', 'database' => ':memory:'];\n",
    );
    file_put_contents(
        "$base/config/encryption.php",
        "<?php\n\nreturn ['key' => " . var_export(base64_encode(random_bytes(32)), true) . "];\n",
    );

    if ($adminConfig !== '') {
        file_put_contents("$base/config/admin.php", "<?php\n\nreturn [\n$adminConfig\n];\n");
    }

    file_put_contents("$base/app/notes/composer.json", json_encode([
        'name' => 'app/notes',
        'autoload' => ['psr-4' => ["ApiPrefixNotes$id\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));
    file_put_contents("$base/app/notes/src/NotesSection.php", apiPrefixSectionClass("ApiPrefixNotes$id"));

    return $base;
}

function apiPrefixSectionClass(
    string $namespace,
): string {
    return <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Admin\\Attributes\\AdminSection;
        use Marko\\Admin\\Contracts\\AdminSectionInterface;

        #[AdminSection(id: 'notes', label: 'Notes', icon: 'pen', sortOrder: 10)]
        class NotesSection implements AdminSectionInterface
        {
            public function getId(): string { return 'notes'; }
            public function getLabel(): string { return 'Notes'; }
            public function getIcon(): string { return 'pen'; }
            public function getSortOrder(): int { return 10; }

            public function getMenuItems(): array
            {
                return [];
            }
        }

        PHP;
}

function apiPrefixAdminUser(): AdminUser
{
    $role = new Role();
    $role->id = 1;
    $role->name = 'Editor';
    $role->slug = 'editor';
    $role->isSuperAdmin = '0';

    $user = new AdminUser();
    $user->id = 5;
    $user->email = 'admin@example.com';
    $user->password = 'hashed';
    $user->name = 'Admin User';
    $user->setRoles(roles: [$role]);

    return $user;
}

/**
 * Boot the project live and compile the discovery cache with the real discovery:cache command.
 */
function apiPrefixCompileDiscoveryCache(
    string $base,
): void {
    $app = new Application(vendorPath: "$base/vendor", modulesPath: "$base/modules", appPath: "$base/app");
    $stream = fopen('php://memory', 'w+');

    try {
        $app->initialize(false);
        $exitCode = $app->commandRunner->run(
            'discovery:cache',
            new Input(['marko', 'discovery:cache']),
            new Output($stream),
        );
        rewind($stream);
        $output = (string) stream_get_contents($stream);
    } finally {
        fclose($stream);
        $app->shutdown();
    }

    if ($exitCode !== 0) {
        throw new RuntimeException("discovery:cache failed:\n$output");
    }
}

function apiPrefixCleanup(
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
            apiPrefixCleanup("$path/$item");
        }
    }

    rmdir($path);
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
        apiPrefixCleanup($base);
    }
});

it('serves the admin API under the configured prefix', function (): void {
    $base = apiPrefixProject("    'route_prefix' => '/backoffice',\n    'name' => 'My Admin',");
    $this->projects[] = $base;
    $admin = TestClient::boot($base)->actingAs(apiPrefixAdminUser(), 'admin');
    $guest = TestClient::boot($base);

    expect($admin->getJson('/backoffice/api/v1/me')->status())->toBe(200)
        ->and($admin->getJson('/backoffice/api/v1/sections')->status())->toBe(200)
        ->and($admin->getJson('/backoffice/api/v1/sections/notes')->status())->toBe(200)
        ->and($guest->getJson('/backoffice/api/v1/me')->status())->toBe(401);
});

it('answers 404 on /admin/api/v1 when another prefix is configured', function (): void {
    $base = apiPrefixProject("    'route_prefix' => '/backoffice',\n    'name' => 'My Admin',");
    $this->projects[] = $base;
    $admin = TestClient::boot($base)->actingAs(apiPrefixAdminUser(), 'admin');

    expect($admin->getJson('/admin/api/v1/me')->status())->toBe(404)
        ->and($admin->getJson('/admin/api/v1/sections')->status())->toBe(404)
        ->and($admin->getJson('/admin/api/v1/sections/notes')->status())->toBe(404);
});

it('keeps every default URL when the prefix is not changed', function (): void {
    $base = apiPrefixProject();
    $this->projects[] = $base;
    $routes = TestClient::boot($base)->application()->container->get(RouteCollection::class);

    $served = array_map(
        fn (RouteDefinition $route): string => "$route->method $route->path",
        array_filter(
            $routes->all(),
            fn (RouteDefinition $route): bool => in_array(
                $route->controller,
                [MeController::class, SectionController::class],
                true,
            ),
        ),
    );
    sort($served);

    expect($served)->toBe([
        'GET /admin/api/v1/me',
        'GET /admin/api/v1/sections',
        'GET /admin/api/v1/sections/{id}',
    ]);
});

it('serves the admin API from the discovery cache with a configured prefix', function (): void {
    $base = apiPrefixProject("    'route_prefix' => '/backoffice',\n    'name' => 'My Admin',");
    $this->projects[] = $base;
    apiPrefixCompileDiscoveryCache($base);

    $client = TestClient::boot($base)->actingAs(apiPrefixAdminUser(), 'admin');
    $isCached = $client->application()->container->get(CachedDiscovery::class)->isCached();

    expect($isCached)->toBeTrue()
        ->and($client->getJson('/backoffice/api/v1/sections/notes')->status())->toBe(200);
});
