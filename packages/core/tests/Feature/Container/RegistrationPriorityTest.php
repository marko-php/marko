<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Discovery\DiscoveryCache;
use Marko\Core\Discovery\DiscoveryCompiler;
use Marko\Core\Exceptions\BindingConflictException;
use Marko\Core\Module\ModuleManifest;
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
function registrationPriorityModule(
    string $dir,
    string $name,
    string $module,
    array $require = [],
    array $classes = [],
): array {
    return ['dir' => $dir, 'name' => $name, 'module' => $module, 'require' => $require, 'classes' => $classes];
}

/**
 * The module both packages require. It stands in for marko/core, which the temporary vendor/ lacks.
 *
 * @return array{dir: string, name: string, module: string, require: array<string, string>, classes: array<string, string>}
 */
function registrationPriorityBase(): array
{
    return registrationPriorityModule('vendor/acme/base', 'acme/base', '[]');
}

/**
 * A vendor package acme/$short that requires the base module.
 *
 * @param array<string, string> $classes
 * @return array{dir: string, name: string, module: string, require: array<string, string>, classes: array<string, string>}
 */
function registrationPriorityPackage(
    string $short,
    string $module,
    array $classes = [],
): array {
    return registrationPriorityModule("vendor/acme/$short", "acme/$short", $module, ['acme/base' => '*'], $classes);
}

/**
 * Source of a class that replaces the shared class through a Preference.
 */
function registrationPriorityPreference(
    string $class,
): string {
    return "use Marko\\Core\\Attributes\\Preference;\n\n"
        . "#[Preference(replaces: {S}::class)]\nclass $class extends {S} {}";
}

/**
 * @param array<array{dir: string, name: string, module: string, require: array<string, string>, classes: array<string, string>}> $modules
 * @return array{base: string, ns: string}
 */
function registrationPriorityProject(
    array $modules,
): array {
    $id = bin2hex(random_bytes(6));
    $base = sys_get_temp_dir() . "/marko-registration-priority-$id";
    $ns = "RegistrationPriority$id";
    $replace = [
        '{ns}' => $ns,
        '{I}' => '\\' . RegistrationPriorityServiceInterface::class,
        '{S}' => '\\' . RegistrationPriorityService::class,
    ];

    foreach (['vendor', 'modules', 'app'] as $dir) {
        mkdir("$base/$dir", 0755, true);
    }

    foreach ($modules as $module) {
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

function registrationPriorityCleanup(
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
function registrationPriorityBoot(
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
 * Boot a live app and return what it threw, or null when it booted.
 */
function registrationPriorityBootFailure(
    string $base,
): ?Throwable {
    try {
        registrationPriorityBoot($base);

        return null;
    } catch (Throwable $exception) {
        return $exception;
    }
}

/**
 * @return list<string> The module names of the app, in load order
 */
function registrationPriorityLoadOrder(
    Application $app,
): array {
    return array_map(fn (ModuleManifest $module): string => $module->name, $app->modules);
}

/**
 * Source of a Preference on the shared class that also names itself, so a test can tell which one won.
 */
function registrationPriorityNamedPreference(
    string $class,
    string $name,
): string {
    return "use Marko\\Core\\Attributes\\Preference;\n\n"
        . "#[Preference(replaces: {S}::class)]\nclass $class extends {S}\n{\n"
        . "    public function name(): string\n    {\n        return '$name';\n    }\n}";
}

/**
 * A project where package acme/one and the app module both replace the shared class.
 * The app module requires acme/one (loads last) or nothing (loads before it).
 *
 * @param array<string, string> $packageClasses More classes of acme/one
 * @return array{base: string, ns: string}
 */
function registrationPriorityAppPreferenceProject(
    bool $appLoadsLast,
    string $packageModule = '[]',
    array $packageClasses = [],
): array {
    return registrationPriorityProject([
        registrationPriorityBase(),
        registrationPriorityPackage('one', $packageModule, [
            'OneService' => registrationPriorityNamedPreference('OneService', 'one'),
            ...$packageClasses,
        ]),
        registrationPriorityModule(
            'app/a',
            'app/a',
            '[]',
            $appLoadsLast ? ['acme/one' => '*'] : [],
            ['AppService' => registrationPriorityNamedPreference('AppService', 'app')],
        ),
    ]);
}

/**
 * Compile the discovery cache from a live boot, with the empty sections marko/routing would own,
 * then boot again from that cache.
 *
 * @return array{live: Application, cached: Application}
 */
function registrationPriorityBootLiveAndCached(
    string $base,
): array {
    $live = registrationPriorityBoot($base);
    $payload = new DiscoveryCompiler($live->container)->compile($live->modules);
    $payload['sections']['routes'] = [];
    $payload['sections']['http_exception_responders'] = [];
    $live->container->get(DiscoveryCache::class)->write($payload);

    $cached = Application::boot($base);
    Assert::assertTrue($cached->container->get(CachedDiscovery::class)->isCached());

    return ['live' => $live, 'cached' => $cached];
}

describe('Registration priority', function (): void {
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
            registrationPriorityCleanup($base);
        }
    });

    it('lets an app module settle a binding conflict between two packages it requires', function (): void {
        $project = registrationPriorityProject([
            registrationPriorityBase(),
            registrationPriorityPackage('one', '[\'bindings\' => [{I}::class => {S}::class]]'),
            registrationPriorityPackage('two', '[\'bindings\' => [{I}::class => {S}::class]]'),
            registrationPriorityModule(
                'app/a',
                'app/a',
                '[\'bindings\' => [{I}::class => fn () => new {S}(\'app\')]]',
                ['acme/one' => '*', 'acme/two' => '*'],
            ),
        ]);
        $this->bases[] = $project['base'];

        $app = registrationPriorityBoot($project['base']);

        expect(registrationPriorityLoadOrder($app))->toBe(['acme/base', 'acme/one', 'acme/two', 'app/a'])
            ->and($app->container->get(RegistrationPriorityServiceInterface::class)->name())->toBe('app');
    });

    it('lets an app module settle a Preference conflict between two packages it requires', function (): void {
        $project = registrationPriorityProject([
            registrationPriorityBase(),
            registrationPriorityPackage('one', '[]', ['OneService' => registrationPriorityPreference('OneService')]),
            registrationPriorityPackage('two', '[]', ['TwoService' => registrationPriorityPreference('TwoService')]),
            registrationPriorityModule(
                'app/a',
                'app/a',
                '[]',
                ['acme/one' => '*', 'acme/two' => '*'],
                ['AppService' => registrationPriorityPreference('AppService')],
            ),
        ]);
        $this->bases[] = $project['base'];

        $app = registrationPriorityBoot($project['base']);

        expect(registrationPriorityLoadOrder($app))->toBe(['acme/base', 'acme/one', 'acme/two', 'app/a'])
            ->and($app->container->get(RegistrationPriorityService::class)::class)
            ->toBe($project['ns'] . '\\AppService');
    });

    it('lets an app module settle an arguments conflict between two packages it requires', function (): void {
        $project = registrationPriorityProject([
            registrationPriorityBase(),
            registrationPriorityPackage('one', '[\'arguments\' => [{S}::class => [\'label\' => \'one\']]]'),
            registrationPriorityPackage('two', '[\'arguments\' => [{S}::class => [\'label\' => \'two\']]]'),
            registrationPriorityModule(
                'app/a',
                'app/a',
                '[\'arguments\' => [{S}::class => [\'label\' => \'app\']]]',
                ['acme/one' => '*', 'acme/two' => '*'],
            ),
        ]);
        $this->bases[] = $project['base'];

        $app = registrationPriorityBoot($project['base']);

        expect(registrationPriorityLoadOrder($app))->toBe(['acme/base', 'acme/one', 'acme/two', 'app/a'])
            ->and($app->container->get(RegistrationPriorityService::class)->name())->toBe('app');
    });

    it(
        'lets an app module settle a binding conflict between two packages it is sequenced after',
        function (): void {
            $project = registrationPriorityProject([
                registrationPriorityBase(),
                registrationPriorityPackage('one', '[\'bindings\' => [{I}::class => {S}::class]]'),
                registrationPriorityPackage('two', '[\'bindings\' => [{I}::class => {S}::class]]'),
                registrationPriorityModule(
                    'app/a',
                    'app/a',
                    '[
    \'sequence\' => [\'after\' => [\'acme/one\', \'acme/two\']],
    \'bindings\' => [{I}::class => fn () => new {S}(\'app\')],
]',
                ),
            ]);
            $this->bases[] = $project['base'];

            $app = registrationPriorityBoot($project['base']);

            expect(registrationPriorityLoadOrder($app))->toBe(['acme/base', 'acme/one', 'acme/two', 'app/a'])
                ->and($app->container->get(RegistrationPriorityServiceInterface::class)->name())->toBe('app');
        },
    );

    it('lets a modules/ module settle a binding conflict between two packages it requires', function (): void {
        $project = registrationPriorityProject([
            registrationPriorityBase(),
            registrationPriorityPackage('one', '[\'bindings\' => [{I}::class => {S}::class]]'),
            registrationPriorityPackage('two', '[\'bindings\' => [{I}::class => {S}::class]]'),
            registrationPriorityModule(
                'modules/m',
                'local/m',
                '[\'bindings\' => [{I}::class => fn () => new {S}(\'modules\')]]',
                ['acme/one' => '*', 'acme/two' => '*'],
            ),
        ]);
        $this->bases[] = $project['base'];

        $app = registrationPriorityBoot($project['base']);

        expect(registrationPriorityLoadOrder($app))->toBe(['acme/base', 'acme/one', 'acme/two', 'local/m'])
            ->and($app->container->get(RegistrationPriorityServiceInterface::class)->name())->toBe('modules');
    });

    it('still throws when two packages bind the same interface and no other module does', function (): void {
        $project = registrationPriorityProject([
            registrationPriorityBase(),
            registrationPriorityPackage('one', '[\'bindings\' => [{I}::class => {S}::class]]'),
            registrationPriorityPackage('two', '[\'bindings\' => [{I}::class => {S}::class]]'),
        ]);
        $this->bases[] = $project['base'];

        $failure = registrationPriorityBootFailure($project['base']);

        expect($failure)->toBeInstanceOf(BindingConflictException::class)
            ->and($failure->getMessage())
            ->toContain('acme/one')
            ->toContain('acme/two');
    });

    it('still throws when two app modules bind the same interface', function (): void {
        $binding = '[\'bindings\' => [{I}::class => {S}::class]]';
        $withoutPackage = registrationPriorityProject([
            registrationPriorityModule('app/a', 'app/a', $binding),
            registrationPriorityModule('app/b', 'app/b', $binding),
        ]);
        $withPackage = registrationPriorityProject([
            registrationPriorityBase(),
            registrationPriorityPackage('one', $binding),
            registrationPriorityModule('app/a', 'app/a', $binding, ['acme/one' => '*']),
            registrationPriorityModule('app/b', 'app/b', $binding, ['acme/one' => '*']),
        ]);
        $this->bases = [$withoutPackage['base'], $withPackage['base']];

        $failures = [
            registrationPriorityBootFailure($withoutPackage['base']),
            registrationPriorityBootFailure($withPackage['base']),
        ];

        expect($failures[0])->toBeInstanceOf(BindingConflictException::class)
            ->and($failures[0]->getMessage())->toContain('app/a')->toContain('app/b')
            ->and($failures[1])->toBeInstanceOf(BindingConflictException::class)
            ->and($failures[1]->getMessage())->toContain('app/a')->toContain('app/b');
    });

    it(
        'lets an app module\'s closure binding set aside a package\'s arguments, whichever loads first',
        function (): void {
            $package = registrationPriorityPackage('one', '[\'arguments\' => [{S}::class => [\'label\' => \'one\']]]');
            $closure = '[\'bindings\' => [{S}::class => fn () => new {S}(\'closure\')]]';
            $loadsLast = registrationPriorityProject([
                registrationPriorityBase(),
                $package,
                registrationPriorityModule('app/a', 'app/a', $closure, ['acme/one' => '*']),
            ]);
            $loadsFirst = registrationPriorityProject([
                registrationPriorityBase(),
                $package,
                registrationPriorityModule('app/a', 'app/a', $closure),
            ]);
            $this->bases = [$loadsLast['base'], $loadsFirst['base']];

            $last = registrationPriorityBoot($loadsLast['base']);
            $first = registrationPriorityBoot($loadsFirst['base']);

            expect(registrationPriorityLoadOrder($last))->toBe(['acme/base', 'acme/one', 'app/a'])
                ->and(registrationPriorityLoadOrder($first))->toBe(['acme/base', 'app/a', 'acme/one'])
                ->and($last->container->get(RegistrationPriorityService::class)->name())->toBe('closure')
                ->and($first->container->get(RegistrationPriorityService::class)->name())->toBe('closure');
        },
    );

    it(
        'applies the app module\'s Preference over a package\'s on a cached boot, whichever loads first',
        function (bool $appLoadsLast): void {
            $project = registrationPriorityAppPreferenceProject($appLoadsLast);
            $this->bases[] = $project['base'];

            ['live' => $live, 'cached' => $cached] = registrationPriorityBootLiveAndCached($project['base']);

            expect(registrationPriorityLoadOrder($live))
                ->toBe($appLoadsLast ? ['acme/base', 'acme/one', 'app/a'] : ['acme/base', 'app/a', 'acme/one'])
                ->and($live->container->get(RegistrationPriorityService::class)::class)
                ->toBe($project['ns'] . '\\AppService')
                ->and($cached->container->get(RegistrationPriorityService::class)::class)
                ->toBe($project['ns'] . '\\AppService');
        },
    )->with([
        'app loads first' => [false],
        'app loads last' => [true],
    ]);

    it(
        'builds the app module\'s Preference through an interface on a cached boot, whichever loads first',
        function (bool $appLoadsLast): void {
            $project = registrationPriorityAppPreferenceProject(
                $appLoadsLast,
                '[\'bindings\' => [{I}::class => {S}::class]]',
            );
            $this->bases[] = $project['base'];

            ['live' => $live, 'cached' => $cached] = registrationPriorityBootLiveAndCached($project['base']);

            expect($live->container->get(RegistrationPriorityServiceInterface::class)->name())->toBe('app')
                ->and($cached->container->get(RegistrationPriorityServiceInterface::class)->name())->toBe('app');
        },
    )->with([
        'app loads first' => [false],
        'app loads last' => [true],
    ]);

    it(
        'runs a plugin on the replaced class on the app module\'s Preference on a cached boot, whichever loads first',
        function (bool $appLoadsLast): void {
            $plugin = "use Marko\\Core\\Attributes\\After;\nuse Marko\\Core\\Attributes\\Plugin;\n\n"
                . "#[Plugin(target: {S}::class)]\nclass ServicePlugin\n{\n"
                . "    #[After]\n    public function name(string \$result): string\n    {\n"
                . "        return \$result . '+plugin';\n    }\n}";
            $project = registrationPriorityAppPreferenceProject($appLoadsLast, '[]', ['ServicePlugin' => $plugin]);
            $this->bases[] = $project['base'];

            ['live' => $live, 'cached' => $cached] = registrationPriorityBootLiveAndCached($project['base']);

            expect($live->container->get(RegistrationPriorityService::class)->name())->toBe('app+plugin')
                ->and($cached->container->get(RegistrationPriorityService::class)->name())->toBe('app+plugin');
        },
    )->with([
        'app loads first' => [false],
        'app loads last' => [true],
    ]);

    it('runs boot callbacks in load order', function (): void {
        $GLOBALS['registrationPriorityBootLog'] = [];
        $boot = fn (string $name): string => "['boot' => function (): void { \$GLOBALS['registrationPriorityBootLog'][] = '$name'; }]";
        $project = registrationPriorityProject([
            registrationPriorityModule('vendor/acme/base', 'acme/base', $boot('acme/base')),
            registrationPriorityPackage('one', $boot('acme/one')),
            registrationPriorityPackage('two', $boot('acme/two')),
            registrationPriorityModule('app/a', 'app/a', $boot('app/a'), ['acme/one' => '*', 'acme/two' => '*']),
        ]);
        $this->bases[] = $project['base'];

        $app = registrationPriorityBoot($project['base']);
        $log = $GLOBALS['registrationPriorityBootLog'];
        unset($GLOBALS['registrationPriorityBootLog']);

        expect(registrationPriorityLoadOrder($app))->toBe(['acme/base', 'acme/one', 'acme/two', 'app/a'])
            ->and($log)->toBe(['acme/base', 'acme/one', 'acme/two', 'app/a']);
    });
});
