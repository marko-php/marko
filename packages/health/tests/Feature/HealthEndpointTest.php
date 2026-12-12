<?php

declare(strict_types=1);

namespace Marko\Health\Tests\Feature;

use Marko\Database\Connection\ConnectionInterface;
use Marko\Health\Checks\CacheHealthCheck;
use Marko\Health\Checks\DatabaseHealthCheck;
use Marko\Health\Checks\FilesystemHealthCheck;
use Marko\Health\Exceptions\HealthException;
use Marko\Health\Registry\HealthCheckRegistry;
use Marko\Testing\Http\TestClient;
use stdClass;

/**
 * Write one app module (app/$name) whose boot callback registers its own
 * health check, named $name. $requires fixes the load order.
 */
function healthModule(
    string $base,
    string $namespace,
    string $name,
    string $requires,
    bool $bindRegistry,
): void {
    $src = "$base/app/$name/src";
    $moduleNamespace = "$namespace\\" . ucfirst($name);
    $class = ucfirst($name) . 'HealthCheck';

    mkdir($src, 0755, true);

    file_put_contents("$base/app/$name/composer.json", json_encode([
        'name' => "app/$name",
        'require' => [$requires => '*'],
        'autoload' => ['psr-4' => ["$moduleNamespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));

    file_put_contents("$src/$class.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $moduleNamespace;

        use Marko\\Health\\Contracts\\HealthCheckInterface;
        use Marko\\Health\\Value\\HealthResult;
        use Marko\\Health\\Value\\HealthStatus;

        class $class implements HealthCheckInterface
        {
            public function getName(): string
            {
                return '$name';
            }

            public function check(): HealthResult
            {
                touch(dirname(__DIR__) . '/ran');

                return new HealthResult(
                    name: '$name',
                    status: HealthStatus::Healthy,
                    message: 'Ok',
                    metadata: [],
                    duration: 0.0,
                );
            }
        }
        PHP);

    $bindings = $bindRegistry
        ? "'bindings' => [\\Marko\\Health\\Registry\\HealthCheckRegistry::class => \\Marko\\Health\\Registry\\HealthCheckRegistry::class],"
        : '';

    file_put_contents("$base/app/$name/module.php", <<<PHP
        <?php

        declare(strict_types=1);

        return [
            $bindings
            'boot' => function (
                \\Marko\\Health\\Registry\\HealthCheckRegistry \$healthCheckRegistry,
                \\$moduleNamespace\\$class \$healthCheck,
            ): void {
                \$healthCheckRegistry->register(\$healthCheck);
            },
        ];
        PHP);
}

/**
 * Build a project whose vendor/marko/* link to this monorepo. Each name in
 * $modules becomes an app module that registers its own check from a boot
 * callback, the way the docs show; each is loaded after the one before it.
 *
 * @param list<string> $extraPackages packages linked next to the five every project needs
 * @param list<string> $checks class names for health.checks
 * @param list<string> $modules names of the app modules, each with a check of that name
 * @param bool $bindRegistry whether each module binds the registry to itself, as the docs showed
 * @param bool $missingDatabase whether the database is a SQLite file that does not exist and may not be created
 * @param string|null $secret the value of health.secret
 * @return array{base: string, namespace: string}
 */
function healthProject(
    array $extraPackages = [],
    array $checks = [],
    array $modules = ['ping'],
    bool $bindRegistry = false,
    bool $missingDatabase = false,
    ?string $secret = null,
): array {
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "HealthEndpoint$id";
    $base = sys_get_temp_dir() . "/marko-health-$id";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app", 0755, true);

    foreach (['core', 'clock', 'config', 'routing', 'health', ...$extraPackages] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    $requires = 'marko/health';

    foreach ($modules as $name) {
        healthModule($base, $namespace, $name, $requires, $bindRegistry);
        $requires = "app/$name";
    }

    file_put_contents(
        "$base/config/health.php",
        '<?php return ' . var_export(['secret' => $secret, 'checks' => $checks], true) . ';',
    );

    // By default the SQLite driver creates a missing file, so a wrong path alone would not fail the check.
    $database = $missingDatabase
        ? ['driver' => 'sqlite', 'database' => "$base/missing.sqlite", 'sqlite' => ['create_if_missing' => false]]
        : ['driver' => 'sqlite', 'database' => ':memory:'];

    file_put_contents("$base/config/database.php", '<?php return ' . var_export($database, true) . ';');

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * Delete a project built by healthProject(). Symlinks are unlinked, never followed.
 */
function healthCleanup(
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
            healthCleanup("$path/$item");
        }
    }

    rmdir($path);
}

beforeEach(function (): void {
    $this->savedEnv = [];

    foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH', 'HEALTH_SECRET'] as $key) {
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
        healthCleanup($project['base']);
    }
});

it('runs a check registered in a boot callback', function (): void {
    $project = $this->projects[] = healthProject();

    $response = TestClient::boot($project['base'])->get('/health');

    expect($response->status())->toBe(200)
        ->and(array_column($response->json()['checks'], 'name'))->toBe(['ping']);
});

it('runs the built-in checks listed in config', function (): void {
    $project = $this->projects[] = healthProject(
        extraPackages: ['cache', 'cache-array', 'filesystem', 'filesystem-local', 'database', 'database-sqlite'],
        checks: [DatabaseHealthCheck::class, CacheHealthCheck::class, FilesystemHealthCheck::class],
        modules: [],
    );

    $response = TestClient::boot($project['base'])->get('/health');
    $checks = $response->json()['checks'];

    expect($response->status())->toBe(200)
        ->and(array_column($checks, 'name'))->toBe(['database', 'cache', 'filesystem'])
        ->and(array_column($checks, 'status'))->toBe(['healthy', 'healthy', 'healthy']);
});

it('throws when health.checks lists a class that is not a health check', function (string $class): void {
    $project = $this->projects[] = healthProject(checks: [$class], modules: []);
    $client = TestClient::boot($project['base']);

    expect(fn () => $client->get('/health'))
        ->toThrow(HealthException::class, $class);
})->with([
    'a class that does not exist' => ['Missing\\NoSuchHealthCheck'],
    'a class that does not implement the interface' => [stdClass::class],
]);

it('shares one registry between boot callbacks and the controller', function (): void {
    $project = $this->projects[] = healthProject(modules: ['alpha', 'beta']);
    $client = TestClient::boot($project['base']);
    $container = $client->application()->container;

    $response = $client->get('/health');

    expect(array_column($response->json()['checks'], 'name'))->toBe(['alpha', 'beta'])
        ->and($container->get(HealthCheckRegistry::class))->toBe($container->get(HealthCheckRegistry::class));
});

it('still shares the registry when an app module binds it to itself', function (): void {
    $project = $this->projects[] = healthProject(bindRegistry: true);

    $response = TestClient::boot($project['base'])->get('/health');

    expect(array_column($response->json()['checks'], 'name'))->toBe(['ping']);
});

it('runs the configured checks before the registered ones', function (): void {
    $project = $this->projects[] = healthProject(
        extraPackages: ['cache', 'cache-array', 'filesystem', 'filesystem-local', 'database', 'database-sqlite'],
        checks: [DatabaseHealthCheck::class, CacheHealthCheck::class],
    );

    $response = TestClient::boot($project['base'])->get('/health');

    expect(array_column($response->json()['checks'], 'name'))->toBe(['database', 'cache', 'ping']);
});

it('answers 503 when a configured check fails', function (): void {
    $project = $this->projects[] = healthProject(
        extraPackages: ['database', 'database-sqlite'],
        checks: [DatabaseHealthCheck::class],
        modules: [],
        missingDatabase: true,
    );

    $response = TestClient::boot($project['base'])->get('/health');
    $json = $response->json();

    expect($response->status())->toBe(503)
        ->and($json['status'])->toBe('unhealthy')
        ->and($json['checks'][0]['message'])->toBe('Database connection failed');
});

it('does not build the configured checks until the endpoint is requested', function (): void {
    $project = $this->projects[] = healthProject(
        extraPackages: ['database', 'database-sqlite'],
        checks: [DatabaseHealthCheck::class],
    );
    $client = TestClient::boot($project['base']);
    $container = $client->application()->container;

    $afterBoot = $container->resolvedInstances(ConnectionInterface::class);
    $client->get('/health');

    expect($afterBoot)->toBeEmpty()
        ->and($container->resolvedInstances(ConnectionInterface::class))->toHaveCount(1);
});

it('runs no check when the request lacks the configured secret', function (): void {
    $project = $this->projects[] = healthProject(
        extraPackages: ['cache', 'cache-array', 'filesystem', 'filesystem-local', 'database', 'database-sqlite'],
        checks: [DatabaseHealthCheck::class, CacheHealthCheck::class, FilesystemHealthCheck::class],
        secret: 's3cret',
    );
    $marker = $project['base'] . '/app/ping/ran';
    $client = TestClient::boot($project['base']);
    $container = $client->application()->container;

    $rejected = $client->get('/health');

    expect($rejected->status())->toBe(404)
        ->and($container->resolvedInstances(ConnectionInterface::class))->toBeEmpty()
        ->and(file_exists($marker))->toBeFalse();

    $accepted = $client->get('/health', headers: ['X-Health-Secret' => 's3cret']);

    expect($accepted->status())->toBe(200)
        ->and(array_column($accepted->json()['checks'], 'name'))->toBe(['database', 'cache', 'filesystem', 'ping'])
        ->and(file_exists($marker))->toBeTrue();
});
