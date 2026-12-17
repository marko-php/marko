<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Discovery\DiscoveryCache;
use Marko\Core\Discovery\DiscoveryCompiler;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Sleep\SleeperInterface;
use Marko\Core\Tests\Feature\Container\RegistrationPriorityService;
use Marko\Core\Tests\Feature\Container\RegistrationPriorityServiceInterface;
use PHPUnit\Framework\Assert;

/**
 * One module of a temporary project. In $module and in the class sources {ns} stands for the
 * test's unique namespace, {I} for the shared interface and {S} for the shared class.
 *
 * @param array<string, string> $require
 * @param array<string, string> $classes Class sources by short name
 * @return array{dir: string, name: string, module: string, require: array<string, string>, classes: array<string, string>}
 */
function fallbackBindingModule(
    string $dir,
    string $name,
    string $module,
    array $require = [],
    array $classes = [],
): array {
    return ['dir' => $dir, 'name' => $name, 'module' => $module, 'require' => $require, 'classes' => $classes];
}

/**
 * A vendor package acme/$short that requires the base module that stands in for marko/core.
 *
 * @param array<string, string> $classes
 * @return array{dir: string, name: string, module: string, require: array<string, string>, classes: array<string, string>}
 */
function fallbackBindingPackage(
    string $short,
    string $module,
    array $classes = [],
): array {
    return fallbackBindingModule("vendor/acme/$short", "acme/$short", $module, ['acme/base' => '*'], $classes);
}

/**
 * Source of a class that extends the shared class and names itself, so a test can tell which one won.
 */
function fallbackBindingNamedClass(
    string $class,
    string $name,
): string {
    return "class $class extends {S}\n{\n    public function name(): string\n    {\n        return '$name';\n    }\n}";
}

/**
 * @param array<array{dir: string, name: string, module: string, require: array<string, string>, classes: array<string, string>}> $modules
 * @return array{base: string, ns: string}
 */
function fallbackBindingProject(
    array $modules,
): array {
    $id = bin2hex(random_bytes(6));
    $base = sys_get_temp_dir() . "/marko-fallback-binding-$id";
    $ns = "FallbackBinding$id";
    $replace = [
        '{ns}' => $ns,
        '{I}' => '\\' . RegistrationPriorityServiceInterface::class,
        '{S}' => '\\' . RegistrationPriorityService::class,
    ];

    foreach (['vendor', 'modules', 'app'] as $dir) {
        mkdir("$base/$dir", 0755, true);
    }

    foreach ([fallbackBindingModule('vendor/acme/base', 'acme/base', '[]'), ...$modules] as $module) {
        $path = "$base/{$module['dir']}";
        mkdir("$path/src", 0755, true);

        file_put_contents("$path/composer.json", json_encode([
            'name' => $module['name'],
            'require' => $module['require'],
            'autoload' => ['psr-4' => ["$ns\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ]));
        file_put_contents(
            "$path/module.php",
            "<?php\n\ndeclare(strict_types=1);\n\nreturn " . strtr($module['module'], $replace) . ";\n",
        );

        foreach ($module['classes'] as $class => $source) {
            $file = "$path/src/$class.php";
            file_put_contents(
                $file,
                "<?php\n\ndeclare(strict_types=1);\n\nnamespace $ns;\n\n" . strtr($source, $replace) . "\n",
            );

            if (str_starts_with($module['dir'], 'vendor/')) {
                // Nothing autoloads the temporary vendor/
                require_once $file;
            }
        }
    }

    return ['base' => $base, 'ns' => $ns];
}

function fallbackBindingCleanup(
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

/**
 * Boot a live app on the project. A failed boot leaves the bootstrap error handler installed.
 */
function fallbackBindingBoot(
    string $base,
): Application {
    $app = new Application(vendorPath: "$base/vendor", modulesPath: "$base/modules", appPath: "$base/app");

    try {
        $app->initialize(false);
    } finally {
        $app->bootstrapErrorHandler->unregister();
    }

    return $app;
}

/**
 * Compile the discovery cache from a live boot, with the empty sections marko/routing would own,
 * then boot again from that cache.
 *
 * @return array{live: Application, cached: Application}
 */
function fallbackBindingBootLiveAndCached(
    string $base,
): array {
    $live = fallbackBindingBoot($base);
    $payload = new DiscoveryCompiler($live->container)->compile($live->modules);
    $payload['sections']['routes'] = [];
    $payload['sections']['http_exception_responders'] = [];
    $live->container->get(DiscoveryCache::class)->write($payload);

    $cached = Application::boot($base);
    Assert::assertTrue($cached->container->get(CachedDiscovery::class)->isCached());

    return ['live' => $live, 'cached' => $cached];
}

describe('Fallback bindings', function (): void {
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
            fallbackBindingCleanup($base);
        }
    });

    it('uses a fallback when no module binds the interface', function (string $fallback): void {
        $project = fallbackBindingProject([
            fallbackBindingPackage(
                'one',
                "['fallbacks' => [{I}::class => $fallback]]",
                ['OneService' => fallbackBindingNamedClass('OneService', 'fallback')],
            ),
        ]);
        $this->bases[] = $project['base'];

        $app = fallbackBindingBoot($project['base']);

        expect($app->container->has(RegistrationPriorityServiceInterface::class))->toBeTrue()
            ->and($app->container->get(RegistrationPriorityServiceInterface::class)->name())->toBe('fallback');
    })->with([
        'class string' => ['{ns}\\OneService::class'],
        'closure' => ['fn () => new {S}(\'fallback\')'],
    ]);

    it(
        'does not compare two fallbacks of the same tier when a module that loads after them binds the interface',
        function (): void {
            $fallback = '[\'fallbacks\' => [{I}::class => {S}::class]]';
            $project = fallbackBindingProject([
                fallbackBindingPackage('one', $fallback),
                fallbackBindingPackage('two', $fallback),
                fallbackBindingModule(
                    'vendor/acme/three',
                    'acme/three',
                    '[\'bindings\' => [{I}::class => fn () => new {S}(\'binding\')]]',
                    ['acme/one' => '*', 'acme/two' => '*'],
                ),
            ]);
            $this->bases[] = $project['base'];

            ['live' => $live, 'cached' => $cached] = fallbackBindingBootLiveAndCached($project['base']);

            expect(array_map(fn (ModuleManifest $module): string => $module->name, $live->modules))
                ->toBe(['acme/base', 'acme/one', 'acme/two', 'acme/three'])
                ->and($live->container->get(RegistrationPriorityServiceInterface::class)->name())->toBe('binding')
                ->and($cached->container->get(RegistrationPriorityServiceInterface::class)->name())->toBe('binding');
        },
    );

    it('does not compare two fallbacks of the same tier when a higher tier declares one', function (): void {
        $fallback = '[\'fallbacks\' => [{I}::class => {S}::class]]';
        $project = fallbackBindingProject([
            fallbackBindingPackage('one', $fallback),
            fallbackBindingPackage('two', $fallback),
            fallbackBindingModule(
                'app/a',
                'app/a',
                '[\'fallbacks\' => [{I}::class => fn () => new {S}(\'app\')]]',
            ),
        ]);
        $this->bases[] = $project['base'];

        ['live' => $live, 'cached' => $cached] = fallbackBindingBootLiveAndCached($project['base']);

        expect($live->container->get(RegistrationPriorityServiceInterface::class)->name())->toBe('app')
            ->and($cached->container->get(RegistrationPriorityServiceInterface::class)->name())->toBe('app');
    });

    it('shares a fallback that a list-style singletons entry names', function (): void {
        $project = fallbackBindingProject([
            fallbackBindingPackage('one', '[\'fallbacks\' => [{I}::class => {S}::class]]'),
            fallbackBindingPackage('two', '[\'singletons\' => [{I}::class]]'),
        ]);
        $this->bases[] = $project['base'];

        $app = fallbackBindingBoot($project['base']);

        expect($app->container->get(RegistrationPriorityServiceInterface::class))
            ->toBe($app->container->get(RegistrationPriorityServiceInterface::class));
    });

    it('applies arguments, a Preference and a plugin to the class a fallback names', function (): void {
        $preference = "use Marko\\Core\\Attributes\\Preference;\n\n"
            . "#[Preference(replaces: OneService::class)]\nclass Replacement extends OneService {}";
        $plugin = "use Marko\\Core\\Attributes\\After;\nuse Marko\\Core\\Attributes\\Plugin;\n\n"
            . "#[Plugin(target: OneService::class)]\nclass OnePlugin\n{\n"
            . "    #[After]\n    public function name(string \$result): string\n    {\n"
            . "        return \$result . '+plugin';\n    }\n}";
        $project = fallbackBindingProject([
            fallbackBindingPackage(
                'one',
                '[\'fallbacks\' => [{I}::class => {ns}\\OneService::class], '
                    . '\'arguments\' => [{ns}\\OneService::class => [\'label\' => \'argued\']]]',
                [
                    'OneService' => 'class OneService extends {S} {}',
                    'Replacement' => $preference,
                    'OnePlugin' => $plugin,
                ],
            ),
        ]);
        $this->bases[] = $project['base'];

        $app = fallbackBindingBoot($project['base']);
        $resolved = $app->container->get(RegistrationPriorityServiceInterface::class);

        expect($resolved)->toBeInstanceOf($project['ns'] . '\\Replacement')
            ->and($resolved->name())->toBe('argued+plugin')
            ->and($app->container->make(RegistrationPriorityServiceInterface::class)->name())->toBe('argued+plugin');
    });

    it('drops the arguments of a lower tier for a class with a closure fallback', function (): void {
        $arguments = fallbackBindingPackage('one', '[\'arguments\' => [{S}::class => [\'label\' => \'one\']]]');
        $closure = fn (string $key): string => "['$key' => [{S}::class => fn () => new {S}('closure')]]";
        $withFallback = fallbackBindingProject([
            $arguments,
            fallbackBindingModule('app/a', 'app/a', $closure('fallbacks')),
        ]);
        $withBinding = fallbackBindingProject([
            $arguments,
            fallbackBindingModule('app/a', 'app/a', $closure('bindings')),
        ]);
        $this->bases = [$withFallback['base'], $withBinding['base']];

        $fallbackApp = fallbackBindingBoot($withFallback['base']);
        $bindingApp = fallbackBindingBoot($withBinding['base']);

        expect($bindingApp->container->get(RegistrationPriorityService::class)->name())->toBe('closure')
            ->and($fallbackApp->container->get(RegistrationPriorityService::class)->name())->toBe('closure');
    });

    it('gives a boot callback the binding of a module that loads after it', function (): void {
        $GLOBALS['fallbackBindingSeen'] = null;
        $project = fallbackBindingProject([
            fallbackBindingPackage(
                'one',
                '[\'fallbacks\' => [{I}::class => fn () => new {S}(\'fallback\')], '
                    . '\'boot\' => function (\Marko\Core\Container\ContainerInterface $container): void { '
                    . '$GLOBALS[\'fallbackBindingSeen\'] = $container->get({I}::class)->name(); }]',
            ),
            fallbackBindingModule(
                'app/a',
                'app/a',
                '[\'bindings\' => [{I}::class => fn () => new {S}(\'binding\')]]',
                ['acme/one' => '*'],
            ),
        ]);
        $this->bases[] = $project['base'];

        $app = fallbackBindingBoot($project['base']);
        $seen = $GLOBALS['fallbackBindingSeen'];
        unset($GLOBALS['fallbackBindingSeen']);

        expect(array_map(fn (ModuleManifest $module): string => $module->name, $app->modules))
            ->toBe(['acme/base', 'acme/one', 'app/a'])
            ->and($seen)->toBe('binding');
    });

    it('lets bind in a boot callback replace a fallback', function (): void {
        $project = fallbackBindingProject([
            fallbackBindingPackage(
                'one',
                '[\'fallbacks\' => [{I}::class => fn () => new {S}(\'fallback\')], '
                    . '\'boot\' => function (\Marko\Core\Container\ContainerInterface $container): void { '
                    . '$container->bind({I}::class, fn () => new {S}(\'booted\')); }]',
            ),
        ]);
        $this->bases[] = $project['base'];

        $app = fallbackBindingBoot($project['base']);

        expect($app->container->get(RegistrationPriorityServiceInterface::class)->name())->toBe('booted');
    });

    it('uses the binding when one module declares both for the same interface', function (): void {
        $project = fallbackBindingProject([
            fallbackBindingPackage(
                'one',
                '[\'bindings\' => [{I}::class => fn () => new {S}(\'binding\')], '
                    . '\'fallbacks\' => [{I}::class => fn () => new {S}(\'fallback\')]]',
            ),
        ]);
        $this->bases[] = $project['base'];

        $app = fallbackBindingBoot($project['base']);

        expect($app->container->get(RegistrationPriorityServiceInterface::class)->name())->toBe('binding');
    });

    it('uses a module\'s fallback instead of the default core binds for SleeperInterface', function (): void {
        $sleeper = "class NoSleeper implements \\Marko\\Core\\Sleep\\SleeperInterface\n{\n"
            . "    public function sleep(int \$milliseconds): void {}\n}";
        $project = fallbackBindingProject([
            fallbackBindingPackage(
                'one',
                '[\'fallbacks\' => [\\Marko\\Core\\Sleep\\SleeperInterface::class => {ns}\\NoSleeper::class]]',
                ['NoSleeper' => $sleeper],
            ),
        ]);
        $this->bases[] = $project['base'];

        $app = fallbackBindingBoot($project['base']);

        expect($app->container->get(SleeperInterface::class))->toBeInstanceOf($project['ns'] . '\\NoSleeper');
    });
});
