<?php

declare(strict_types=1);

namespace Marko\AdminAuth\Tests\Feature\DashboardWidgetPermissionBoot;

use Marko\AdminAuth\Contracts\PermissionRegistryInterface;
use Marko\AdminAuth\Exceptions\AdminAuthException;
use Marko\AdminAuth\RegisteredPermission;
use Marko\Core\Application;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Module\ModuleManifest;

const WIDGET_BOOT_PACKAGES = [
    'admin',
    'admin-auth',
    'authentication',
    'authentication-database',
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
    'session',
    'session-file',
    'validation',
];

/**
 * A project in a temp folder with the real packages symlinked in and one app module
 * (app/shop) holding a dashboard widget.
 *
 * The widget names $permission. With 'section', an admin section declares the key with
 * #[AdminPermission]. With 'always', the module's boot callback registers it by hand.
 * With 'flag', it registers it by hand only while the file `register-permission` exists
 * in the project root.
 *
 * @param 'section'|'always'|'flag'|null $declaredBy
 * @return array{base: string, namespace: string}
 */
function widgetBootProject(
    string $permission,
    ?string $declaredBy = null,
): array {
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "WidgetBoot$id";
    $base = sys_get_temp_dir() . "/marko-widget-boot-$id";
    $src = "$base/app/shop/src";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir($src, 0755, true);

    foreach (WIDGET_BOOT_PACKAGES as $package) {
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
    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        // Depending on marko/admin-auth makes app/shop boot after it.
        'require' => ['marko/admin-auth' => '*'],
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));

    $permissionArgument = $permission !== '' ? ", permission: '$permission'" : '';
    file_put_contents("$src/SalesWidget.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Admin\\Attributes\\DashboardWidget;
        use Marko\\Admin\\Contracts\\DashboardWidgetInterface;

        #[DashboardWidget(id: 'sales', label: 'Sales'$permissionArgument)]
        class SalesWidget implements DashboardWidgetInterface
        {
            public function render(): string { return 'sales'; }
        }

        PHP);

    if ($declaredBy === 'section') {
        file_put_contents("$src/ReportsSection.php", <<<PHP
            <?php

            declare(strict_types=1);

            namespace $namespace;

            use Marko\\Admin\\Attributes\\AdminPermission;
            use Marko\\Admin\\Attributes\\AdminSection;
            use Marko\\Admin\\Contracts\\AdminSectionInterface;

            #[AdminSection(id: 'reports', label: 'Reports', icon: 'box', sortOrder: 10)]
            #[AdminPermission(id: '$permission', label: 'View sales')]
            class ReportsSection implements AdminSectionInterface
            {
                public function getId(): string { return 'reports'; }
                public function getLabel(): string { return 'Reports'; }
                public function getIcon(): string { return 'box'; }
                public function getSortOrder(): int { return 10; }
                public function getMenuItems(): array { return []; }
            }

            PHP);
    }

    $condition = match ($declaredBy) {
        'always' => 'true',
        'flag' => 'file_exists(' . var_export("$base/register-permission", true) . ')',
        default => 'false',
    };
    file_put_contents("$base/app/shop/module.php", <<<PHP
        <?php

        declare(strict_types=1);

        return [
            'boot' => function (\\Marko\\AdminAuth\\Contracts\\PermissionRegistryInterface \$permissionRegistry): void {
                if ($condition && '$permission' !== '' && '$declaredBy' !== 'section') {
                    \$permissionRegistry->register(key: '$permission', label: 'View sales', group: 'Reports');
                }
            },
        ];
        PHP);

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * Delete a project built by widgetBootProject(). Symlinks are unlinked, never followed.
 */
function widgetBootCleanup(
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
            widgetBootCleanup("$path/$item");
        }
    }

    rmdir($path);
}

function widgetBootApplication(
    string $base,
): Application {
    return new Application(vendorPath: "$base/vendor", modulesPath: "$base/modules", appPath: "$base/app");
}

/**
 * @return array<string>
 */
function widgetBootPermissionKeys(
    Application $app,
): array {
    return array_map(
        fn (RegisteredPermission $permission): string => $permission->key,
        $app->container->get(PermissionRegistryInterface::class)->all(),
    );
}

/**
 * Run `marko discovery:cache` in a separate PHP process (booting live, as the CLI does).
 *
 * @return array{exitCode: int, output: string}
 */
function widgetBootDiscoveryCache(
    string $base,
): array {
    $autoload = dirname(__DIR__, 4) . '/vendor/autoload.php';
    $script = 'require ' . var_export($autoload, true) . ';'
        . '$_ENV["APP_ENV"] = "production";'
        . '$app = new Marko\Core\Application(' . var_export("$base/vendor", true) . ', '
        . var_export("$base/modules", true) . ', ' . var_export("$base/app", true) . ');'
        . 'try { $app->initialize(false); } catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(); exit(1); }'
        . 'exit($app->commandRunner->run("discovery:cache", new Marko\Core\Command\Input(["marko", "discovery:cache"]), new Marko\Core\Command\Output(fopen("php://stdout", "w"))));';

    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $exitCode);

    return ['exitCode' => $exitCode, 'output' => implode("\n", $output)];
}

describe('dashboard widget permission boot check', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        // Production, so a boot uses the discovery cache whenever one exists.
        $_ENV['APP_ENV'] = 'production';
        $this->projects = [];
        $this->apps = [];
    });

    afterEach(function (): void {
        foreach ($this->apps as $app) {
            $app->shutdown();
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

        foreach ($this->projects as $project) {
            widgetBootCleanup($project['base']);
        }
    });

    it('fails a live boot when a dashboard widget names a permission that is not registered', function (): void {
        $project = $this->projects[] = widgetBootProject('reports.sales.view');
        $app = widgetBootApplication($project['base']);

        try {
            $app->initialize();
            $this->fail('Expected AdminAuthException');
        } catch (AdminAuthException $e) {
            // A failed boot leaves the bootstrap error handler installed for the uncaught exception
            $app->bootstrapErrorHandler->unregister();
            expect($e->getMessage())->toContain("'sales'")
                ->toContain($project['namespace'] . '\\SalesWidget')
                ->toContain('reports.sales.view')
                ->and($e->getSuggestion())->toContain('#[AdminPermission]')
                ->toContain('PermissionRegistryInterface::register()');
        }
    });

    it('boots when the widget permission is declared on an admin section', function (): void {
        $project = $this->projects[] = widgetBootProject('reports.sales.view', 'section');
        $app = $this->apps[] = widgetBootApplication($project['base']);
        $app->initialize();

        $keys = widgetBootPermissionKeys($app);

        expect($keys)->toContain('reports.sales.view');
    });

    it('boots when the widget permission is registered by hand in an app module boot callback', function (): void {
        $project = $this->projects[] = widgetBootProject('reports.sales.view', 'always');
        $app = $this->apps[] = widgetBootApplication($project['base']);
        $app->initialize();

        $moduleNames = array_map(fn (ModuleManifest $module): string => $module->name, $app->modules);
        $keys = widgetBootPermissionKeys($app);

        // The key is registered after marko/admin-auth boots, so only a post-boot check sees it.
        expect(array_search('app/shop', $moduleNames, true))
            ->toBeGreaterThan(array_search('marko/admin-auth', $moduleNames, true))
            ->and($keys)->toContain('reports.sales.view');
    });

    it('boots when a widget names no permission', function (): void {
        $project = $this->projects[] = widgetBootProject('');
        $app = $this->apps[] = widgetBootApplication($project['base']);
        $app->initialize();

        expect($app->container->get(PermissionRegistryInterface::class)->all())->toBeEmpty();
    });

    it('fails discovery:cache on an unknown widget permission and writes no cache', function (): void {
        $project = $this->projects[] = widgetBootProject('reports.sales.view');

        $result = widgetBootDiscoveryCache($project['base']);

        expect($result['exitCode'])->not->toBe(0)
            ->and($result['output'])->toContain(AdminAuthException::class)
            ->toContain('reports.sales.view')
            ->and(glob($project['base'] . '/storage/cache/discovery*'))->toBeEmpty();
    });

    it('does not check widget permissions on a cached boot', function (): void {
        $project = $this->projects[] = widgetBootProject('reports.sales.view', 'flag');
        $flag = $project['base'] . '/register-permission';
        touch($flag);

        $result = widgetBootDiscoveryCache($project['base']);
        expect($result['exitCode'])->toBe(0, $result['output']);

        // The permission is no longer registered, so a live boot would fail.
        unlink($flag);

        $app = $this->apps[] = widgetBootApplication($project['base']);
        $app->initialize();

        $keys = widgetBootPermissionKeys($app);

        expect($app->container->get(CachedDiscovery::class)->isCached())->toBeTrue()
            ->and($keys)->not->toContain('reports.sales.view');
    });
});
