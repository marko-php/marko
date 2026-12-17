<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Discovery\DiscoveryCache;
use Marko\Core\Discovery\DiscoveryCompiler;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Routing\Router;

/**
 * A project with one app module whose boot callback records that it ran.
 *
 * @return array{base: string, key: string}
 */
function applicationConfigureProject(): array
{
    $id = bin2hex(random_bytes(6));
    $base = sys_get_temp_dir() . "/marko-application-configure-$id";
    $key = "__marko_application_configure_$id";

    foreach (["$base/vendor", "$base/app/zeta"] as $dir) {
        mkdir($dir, 0755, true);
    }

    file_put_contents("$base/app/zeta/composer.json", json_encode([
        'name' => 'app/zeta',
        'extra' => ['marko' => ['module' => true]],
    ]));
    file_put_contents(
        "$base/app/zeta/module.php",
        "<?php\n\nreturn ['boot' => function (): void { \$GLOBALS['$key'][] = 'module boot'; }];\n",
    );

    return ['base' => $base, 'key' => $key];
}

function applicationConfigureCleanup(
    string $dir,
): void {
    if (!is_dir($dir)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($dir);
}

function applicationConfigureApplication(
    string $base,
): Application {
    return new Application(vendorPath: "$base/vendor", modulesPath: "$base/modules", appPath: "$base/app");
}

/**
 * What the configure closure sees: whether the module boot callback and routing already ran.
 */
function applicationConfigureProbe(
    string $key,
): Closure {
    return function (ContainerInterface $container) use ($key): void {
        $GLOBALS[$key][] = [
            'module repository' => $container->has(ModuleRepositoryInterface::class),
            'router registered' => isset($container->resolvedInstances()[Router::class]),
            'module booted' => in_array('module boot', $GLOBALS[$key] ?? [], true),
        ];
    };
}

describe('Application configure step', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $_ENV['APP_ENV'] = 'production';
        $this->project = applicationConfigureProject();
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

        unset($GLOBALS[$this->project['key']]);
        applicationConfigureCleanup($this->project['base']);
    });

    it(
        'runs the configure closure before routes are discovered and before any module boot callback',
        function (): void {
            $key = $this->project['key'];

            applicationConfigureApplication($this->project['base'])
                ->initialize(false, applicationConfigureProbe($key));

            expect($GLOBALS[$key])->toBe([
                ['module repository' => true, 'router registered' => false, 'module booted' => false],
                'module boot',
            ]);
        },
    );

    it('runs the configure closure on a cached boot too', function (): void {
        $key = $this->project['key'];
        $live = applicationConfigureApplication($this->project['base']);
        $live->initialize(false);
        $payload = new DiscoveryCompiler($live->container)->compile($live->modules);
        // marko/routing is autoloadable here but not installed as a module, so add its sections by hand.
        $payload['sections']['routes'] = [];
        $payload['sections']['http_exception_responders'] = [];
        $live->container->get(DiscoveryCache::class)->write($payload);
        unset($GLOBALS[$key]);

        $cached = applicationConfigureApplication($this->project['base']);
        $cached->initialize(configure: applicationConfigureProbe($key));

        expect($cached->container->get(DiscoveryCache::class)->exists())->toBeTrue()
            ->and($GLOBALS[$key])->toBe([
                ['module repository' => true, 'router registered' => false, 'module booted' => false],
                'module boot',
            ]);
    });
});
