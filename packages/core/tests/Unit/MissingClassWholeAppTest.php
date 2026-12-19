<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Discovery\DiscoveryCache;
use Marko\Core\Discovery\DiscoveryCompiler;
use Marko\Core\Exceptions\ModuleException;

/**
 * A project with one app module whose PSR-4 namespace is unique to this call, so a class that
 * failed to load in this process cannot hide the error of the next boot.
 *
 * @param array<string, string> $classes short class name => body of the class (after the namespace line)
 * @return array{base: string, namespace: string}
 */
function wholeAppProject(
    array $classes,
): array {
    $id = bin2hex(random_bytes(6));
    $base = sys_get_temp_dir() . "/marko-whole-app-$id";
    $namespace = "WholeApp$id";

    mkdir("$base/vendor/acme/core", 0755, true);
    mkdir("$base/app/reports/src", 0755, true);

    file_put_contents("$base/vendor/acme/core/composer.json", json_encode([
        'name' => 'acme/core',
        'extra' => ['marko' => ['module' => true]],
    ]));
    file_put_contents("$base/app/reports/composer.json", json_encode([
        'name' => 'app/reports',
        'require' => ['acme/core' => '*'],
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));
    file_put_contents("$base/app/reports/module.php", "<?php\n\nreturn ['sequence' => ['after' => ['acme/core']]];\n");

    foreach ($classes as $name => $body) {
        file_put_contents(
            "$base/app/reports/src/$name.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n"
                . str_replace('NAMESPACE', $namespace, $body),
        );
    }

    return ['base' => $base, 'namespace' => $namespace];
}

function wholeAppApplication(
    string $base,
): Application {
    return new Application(vendorPath: "$base/vendor", modulesPath: "$base/modules", appPath: "$base/app");
}

/**
 * Write the discovery cache from a live boot of a correct app. marko/routing is autoloadable in this
 * monorepo but not a module of the temporary app, so its sections are added empty.
 */
function wholeAppCompileCache(
    string $base,
): string {
    $live = wholeAppApplication($base);
    $live->initialize(false);
    $payload = new DiscoveryCompiler($live->container)->compile($live->modules);
    $payload['sections']['routes'] = [];
    $payload['sections']['http_exception_responders'] = [];
    $cache = $live->container->get(DiscoveryCache::class);
    $cache->write($payload);

    return $cache->path();
}

function wholeAppCleanup(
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

describe('a missing Marko class in a whole app', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $_ENV['APP_ENV'] = 'production';
        $this->bases = [];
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

        foreach ($this->bases as $base) {
            wholeAppCleanup($base);
        }
    });

    it('stops a live boot for a missing Marko attribute on a controller and on an observer', function (
        string $className,
        string $body,
        string $subject,
    ): void {
        $project = wholeAppProject([$className => $body]);
        $this->bases[] = $project['base'];

        $caught = null;

        try {
            Application::boot($project['base']);
        } catch (ModuleException $e) {
            $caught = $e;
            // A failed boot leaves the bootstrap error handler installed, and boot() hides the app.
            restore_exception_handler();
        }

        expect($caught)->toBeInstanceOf(ModuleException::class)
            ->and($caught->getMessage())->toBe(
                "Attribute class 'Marko\\Nope\\Attributes\\Gone' on "
                . str_replace('NAME', $project['namespace'] . '\\' . $className, $subject)
                . ' does not exist',
            )
            ->and($caught->getContext())->toBe(
                'While loading ' . realpath($project['base']) . "/app/reports/src/$className.php",
            )
            ->and($caught->getSuggestion())->toContain('composer require marko/nope');
    })->with([
        'controller' => [
            'ReportController',
            <<<'PHP'
            use Marko\Nope\Attributes\Gone;
            use Marko\Routing\Attributes\Get;

            class ReportController
            {
                #[Get('/reports')]
                #[Gone]
                public function index(): void {}
            }
            PHP,
            'method NAME::index()',
        ],
        'observer' => [
            'ReportObserver',
            <<<'PHP'
            use Marko\Core\Attributes\Observer;
            use Marko\Nope\Attributes\Gone;

            #[Gone]
            #[Observer(event: 'NAMESPACE\ReportBuilt')]
            class ReportObserver
            {
                public function handle(): void {}
            }
            PHP,
            'class NAME',
        ],
    ]);

    it('fails discovery:cache and keeps the existing cache file', function (): void {
        $project = wholeAppProject([
            'ReportObserver' => <<<'PHP'
            use Marko\Core\Attributes\Observer;

            #[Observer(event: 'NAMESPACE\ReportBuilt')]
            class ReportObserver
            {
                public function handle(): void {}
            }
            PHP,
        ]);
        $this->bases[] = $project['base'];
        $cachePath = wholeAppCompileCache($project['base']);
        $before = file_get_contents($cachePath);

        // The command boots live, so the error comes from the boot, before it can write anything.
        file_put_contents(
            $project['base'] . '/app/reports/src/ReportSummary.php',
            "<?php\n\nnamespace {$project['namespace']};\n\nuse Marko\\Nope\\Attributes\\Gone;\n\n#[Gone]\nclass ReportSummary {}\n",
        );

        $app = wholeAppApplication($project['base']);

        expect(fn () => $app->initialize(false))
            ->toThrow(ModuleException::class, "Attribute class 'Marko\\Nope\\Attributes\\Gone'")
            ->and(file_get_contents($cachePath))->toBe($before);

        $app->bootstrapErrorHandler->unregister();
    });

    it('boots from an existing discovery cache without checking again', function (): void {
        $project = wholeAppProject([
            'ReportObserver' => <<<'PHP'
            use Marko\Core\Attributes\Observer;

            #[Observer(event: 'NAMESPACE\ReportBuilt')]
            class ReportObserver
            {
                public function handle(): void {}
            }
            PHP,
        ]);
        $this->bases[] = $project['base'];
        wholeAppCompileCache($project['base']);

        $broken = $project['namespace'] . '\\ReportSummary';
        file_put_contents(
            $project['base'] . '/app/reports/src/ReportSummary.php',
            "<?php\n\nnamespace {$project['namespace']};\n\nuse Marko\\Nope\\Attributes\\Gone;\n\n#[Gone]\nclass ReportSummary {}\n",
        );
        $_ENV['DISCOVERY_CACHE_ENABLED'] = '1';

        $app = wholeAppApplication($project['base']);
        $app->initialize();

        expect($app->observerRegistry->getObserversFor($project['namespace'] . '\\ReportBuilt'))->toHaveCount(1)
            ->and(class_exists($broken, false))->toBeFalse();
    });

    it('boots an app whose module uses attributes that are not from Marko', function (): void {
        $project = wholeAppProject([
            'ReportObserver' => <<<'PHP'
            use JetBrains\PhpStorm\Pure;
            use Marko\Core\Attributes\Observer;
            use SensitiveParameter;

            #[Observer(event: 'NAMESPACE\ReportBuilt')]
            #[Audited]
            class ReportObserver
            {
                #[Pure]
                #[Override]
                public function handle(#[SensitiveParameter] string $report = ''): void {}
            }
            PHP,
        ]);
        $this->bases[] = $project['base'];

        $app = Application::boot($project['base']);

        expect($app->observerRegistry->getObserversFor($project['namespace'] . '\\ReportBuilt'))->toHaveCount(1);
    });

    it('stops the boot when an attribute of the app cannot be loaded, whatever the file order', function (
        string $userName,
    ): void {
        $project = wholeAppProject([
            $userName => <<<'PHP'
            #[Vendored]
            class NAME {}
            PHP,
            'Vendored' => <<<'PHP'
            use Attribute;
            use Vendor\Missing\Base;

            #[Attribute]
            class Vendored extends Base {}
            PHP,
        ]);
        $this->bases[] = $project['base'];
        $userFile = $project['base'] . "/app/reports/src/$userName.php";
        file_put_contents($userFile, str_replace('NAME', $userName, (string) file_get_contents($userFile)));

        $caught = null;

        try {
            Application::boot($project['base']);
        } catch (Error $e) {
            $caught = $e;
            // A failed boot leaves the bootstrap error handler installed
            restore_exception_handler();
        }

        expect($caught)->toBeInstanceOf(Error::class)
            ->and($caught->getMessage())->toContain('Vendor\\Missing\\Base');
    })->with([
        'a file that sorts before the attribute' => ['AaaUser'],
        'a file that sorts after the attribute' => ['ZzzUser'],
    ]);
});
