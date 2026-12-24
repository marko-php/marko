<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Discovery\DiscoveryCache;
use Marko\Core\Discovery\DiscoveryCompiler;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PreferenceConflictException;

/**
 * A project with one app module whose PSR-4 namespace is unique to this call, so a class that
 * failed to load in this process cannot hide the error of the next boot.
 *
 * @param array<string, string> $classes short class name => body of the class (after the namespace line)
 * @param array<string, string> $disabledClasses the same, for a second app module that is disabled,
 *                                               in the namespace "{namespace}Archive"
 * @return array{base: string, namespace: string}
 */
function wholeAppProject(
    array $classes,
    array $disabledClasses = [],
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

    if ($disabledClasses !== []) {
        mkdir("$base/app/archive/src", 0755, true);
        file_put_contents("$base/app/archive/composer.json", json_encode([
            'name' => 'app/archive',
            'autoload' => ['psr-4' => ["{$namespace}Archive\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ]));
        file_put_contents("$base/app/archive/module.php", "<?php\n\nreturn ['enabled' => false];\n");
    }

    foreach ($disabledClasses as $name => $body) {
        file_put_contents(
            "$base/app/archive/src/$name.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace}Archive;\n\n$body",
        );
    }

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * The body of an observer class that loads without an error.
 */
function wholeAppObserverSource(): string
{
    return <<<'PHP'
        use Marko\Core\Attributes\Observer;

        #[Observer(event: 'NAMESPACE\ReportBuilt')]
        class ReportObserver
        {
            public function handle(): void {}
        }
        PHP;
}

function wholeAppApplication(
    string $base,
): Application {
    return new Application("$base/vendor", "$base/modules", "$base/app");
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

/**
 * Add a class with a Preference for a class that does not exist to the app module.
 *
 * @param array{base: string, namespace: string} $project
 * @return string the part of the error message that names the missing class
 */
function wholeAppWriteGonePreference(
    array $project,
): string {
    file_put_contents(
        $project['base'] . '/app/reports/src/GoneReplacement.php',
        "<?php\n\nnamespace {$project['namespace']};\n\nuse Marko\\Core\\Attributes\\Preference;\n\n"
            . "#[Preference(replaces: GoneReport::class)]\nclass GoneReplacement {}\n",
    );

    return "that replaces '{$project['namespace']}\\GoneReport', but no class with this name exists";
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
            restore_error_handler();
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
        $project = wholeAppProject(['ReportObserver' => wholeAppObserverSource()]);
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
        $project = wholeAppProject(['ReportObserver' => wholeAppObserverSource()]);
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

    it('stops a live boot and discovery:cache for a preference that replaces a missing class', function (): void {
        $project = wholeAppProject(['ReportObserver' => wholeAppObserverSource()]);
        $this->bases[] = $project['base'];
        $cachePath = wholeAppCompileCache($project['base']);
        $before = file_get_contents($cachePath);
        $message = wholeAppWriteGonePreference($project);

        // With the cache file there, boot() reads it: the command boots live, as discovery:cache does
        $app = wholeAppApplication($project['base']);

        expect(fn () => $app->initialize(false))->toThrow(PreferenceConflictException::class, $message)
            ->and(file_get_contents($cachePath))->toBe($before);

        $app->bootstrapErrorHandler->unregister();

        $withoutCache = wholeAppProject([]);
        $this->bases[] = $withoutCache['base'];
        $message = wholeAppWriteGonePreference($withoutCache);
        $caught = null;

        try {
            Application::boot($withoutCache['base']);
        } catch (PreferenceConflictException $e) {
            $caught = $e;
            restore_exception_handler();
            restore_error_handler();
        }

        expect($caught)->toBeInstanceOf(PreferenceConflictException::class)
            ->and($caught->getMessage())->toContain($message);
    });

    it('accepts a preference for a class of a disabled module', function (): void {
        $project = wholeAppProject(
            [
                'ArchiveReplacement' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use NAMESPACEArchive\ArchivedReport;

                #[Preference(replaces: ArchivedReport::class)]
                class ArchiveReplacement {}
                PHP,
            ],
            [
                'ArchivedReport' => "class ArchivedReport {}\n",
            ],
        );
        $this->bases[] = $project['base'];

        $app = Application::boot($project['base']);
        $namespace = $project['namespace'];

        expect($app->preferenceRegistry->getPreference("{$namespace}Archive\\ArchivedReport"))
            ->toBe("$namespace\\ArchiveReplacement");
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
            restore_error_handler();
        }

        expect($caught)->toBeInstanceOf(Error::class)
            ->and($caught->getMessage())->toContain('Vendor\\Missing\\Base');
    })->with([
        'a file that sorts before the attribute' => ['AaaUser'],
        'a file that sorts after the attribute' => ['ZzzUser'],
    ]);
});
