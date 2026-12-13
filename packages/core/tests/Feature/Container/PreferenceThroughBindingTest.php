<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Discovery\DiscoveryCache;
use Marko\Core\Discovery\DiscoveryCompiler;
use Marko\Core\Exceptions\PluginException;

/**
 * Source of the fixture classes, with {ns} standing for the test's unique namespace.
 *
 * I is an interface, O implements I, M extends O and replaces O, N extends M and replaces M.
 *
 * @return array<string, string>
 */
function preferenceThroughBindingSources(): array
{
    return [
        'I' => 'interface I {}',
        'O' => "class O implements I\n{\n    public function __construct(\n        public string \$label = 'plain',\n    ) {}\n}",
        'M' => "use Marko\\Core\\Attributes\\Preference;\n\n#[Preference(replaces: O::class)]\nclass M extends O {}",
        'N' => "use Marko\\Core\\Attributes\\Preference;\n\n#[Preference(replaces: M::class)]\nclass N extends M {}",
    ];
}

/**
 * A project with one app module. The module.php source may use {ns}.
 *
 * @param array<string> $classes
 * @param array<string, string> $overrides Replacement class sources by short name
 * @return array{base: string, ns: string}
 */
function preferenceThroughBindingProject(
    string $moduleSource,
    array $classes,
    array $overrides = [],
): array {
    $id = bin2hex(random_bytes(6));
    $base = sys_get_temp_dir() . "/marko-preference-through-binding-$id";
    $ns = "PreferenceThroughBinding$id";
    $sources = [...preferenceThroughBindingSources(), ...$overrides];

    foreach (["$base/vendor", "$base/modules", "$base/app/shop/src"] as $dir) {
        mkdir($dir, 0755, true);
    }

    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'autoload' => ['psr-4' => ["$ns\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));
    file_put_contents(
        "$base/app/shop/module.php",
        "<?php\n\ndeclare(strict_types=1);\n\nreturn " . str_replace('{ns}', $ns, $moduleSource) . ";\n",
    );

    foreach ($classes as $class) {
        file_put_contents(
            "$base/app/shop/src/$class.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace $ns;\n\n" . $sources[$class] . "\n",
        );
    }

    return ['base' => $base, 'ns' => $ns];
}

function preferenceThroughBindingCleanup(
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
 * Compile the discovery cache from a live boot, with the empty sections marko/routing would own.
 */
function preferenceThroughBindingCompile(
    string $base,
): void {
    $live = new Application(vendorPath: "$base/vendor", modulesPath: "$base/modules", appPath: "$base/app");
    $live->initialize(false);
    $payload = new DiscoveryCompiler($live->container)->compile($live->modules);
    $payload['sections']['routes'] = [];
    $payload['sections']['http_exception_responders'] = [];
    $live->container->get(DiscoveryCache::class)->write($payload);
}

/**
 * Fixture sources for the plugin tests: I declares name(), O/M/N return their own letter, and each
 * plugin appends a suffix to the result. Bad and Q replace a class and an interface without being
 * a subtype of it, and F is a final class that replaces I.
 *
 * @return array<string, string>
 */
function preferenceThroughBindingPluginSources(): array
{
    $plugin = fn (string $target, string $suffix): string => "use Marko\\Core\\Attributes\\After;\n"
        . "use Marko\\Core\\Attributes\\Plugin;\n\n"
        . "#[Plugin(target: $target::class)]\nclass {$target}Plugin\n{\n"
        . "    #[After]\n    public function name(string \$result): string\n    {\n"
        . "        return \$result . '$suffix';\n    }\n}";

    return [
        'I' => "interface I\n{\n    public function name(): string;\n}",
        'O' => "class O implements I\n{\n    public function name(): string\n    {\n        return 'O';\n    }\n}",
        'M' => "use Marko\\Core\\Attributes\\Preference;\n\n#[Preference(replaces: O::class)]\n"
            . "class M extends O\n{\n    public function name(): string\n    {\n        return 'M';\n    }\n}",
        'N' => "use Marko\\Core\\Attributes\\Preference;\n\n#[Preference(replaces: M::class)]\n"
            . "class N extends M\n{\n    public function name(): string\n    {\n        return 'N';\n    }\n}",
        'F' => "use Marko\\Core\\Attributes\\Preference;\n\n#[Preference(replaces: I::class)]\n"
            . "final class F implements I\n{\n    public function name(): string\n    {\n        return 'F';\n    }\n}",
        'Bad' => "use Marko\\Core\\Attributes\\Preference;\n\n#[Preference(replaces: O::class)]\nclass Bad {}",
        'Q' => "use Marko\\Core\\Attributes\\Preference;\n\n#[Preference(replaces: I::class)]\nclass Q {}",
        'IPlugin' => $plugin('I', '+i'),
        'OPlugin' => $plugin('O', '+o'),
        'MPlugin' => $plugin('M', '+m'),
    ];
}

/**
 * A project like preferenceThroughBindingProject() whose classes come from the plugin fixtures.
 *
 * @param array<string> $classes
 * @return array{base: string, ns: string}
 */
function preferenceThroughBindingPluginProject(
    string $moduleSource,
    array $classes,
): array {
    return preferenceThroughBindingProject($moduleSource, $classes, preferenceThroughBindingPluginSources());
}

/**
 * Boot a live app and return what it threw, or null when it booted.
 */
function preferenceThroughBindingBootFailure(
    string $base,
): ?Throwable {
    $app = new Application(vendorPath: "$base/vendor", modulesPath: "$base/modules", appPath: "$base/app");

    try {
        $app->initialize(false);

        return null;
    } catch (Throwable $exception) {
        return $exception;
    } finally {
        // A failed boot leaves the bootstrap error handler installed for the uncaught exception
        $app->bootstrapErrorHandler->unregister();
    }
}

describe('Preference through a binding', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $_ENV['APP_ENV'] = 'production';
        $this->base = null;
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

        if ($this->base !== null) {
            preferenceThroughBindingCleanup($this->base);
        }
    });

    it('resolves an interface to the Preference of the class it is bound to', function (): void {
        $project = preferenceThroughBindingProject(
            "['bindings' => [\\{ns}\\I::class => \\{ns}\\O::class]]",
            ['I', 'O', 'M'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);

        expect($app->container->get($project['ns'] . '\\I')::class)->toBe($project['ns'] . '\\M');
    });

    it('follows a Preference chain from a bound class to the last replacement', function (): void {
        $project = preferenceThroughBindingProject(
            "['bindings' => [\\{ns}\\I::class => \\{ns}\\O::class]]",
            ['I', 'O', 'M', 'N'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);

        expect($app->container->get($project['ns'] . '\\I')::class)->toBe($project['ns'] . '\\N');
    });

    it('shares one replacement instance for a singleton interface', function (): void {
        $project = preferenceThroughBindingProject(
            "['singletons' => [\\{ns}\\I::class => \\{ns}\\O::class]]",
            ['I', 'O', 'M'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);
        $shared = $app->container->get($project['ns'] . '\\I');

        expect($shared::class)->toBe($project['ns'] . '\\M')
            ->and($app->container->get($project['ns'] . '\\I'))->toBe($shared)
            ->and($app->container->get($project['ns'] . '\\O'))->not->toBe($shared);
    });

    it(
        'builds the replacement with the replaced class\'s arguments when resolved through an interface',
        function (): void {
            $project = preferenceThroughBindingProject(
                "[
    'bindings' => [\\{ns}\\I::class => \\{ns}\\O::class],
    'arguments' => [\\{ns}\\O::class => ['label' => 'configured']],
]",
                ['I', 'O', 'M'],
            );
            $this->base = $project['base'];

            $app = Application::boot($project['base']);
            $built = $app->container->get($project['ns'] . '\\I');

            expect($built::class)->toBe($project['ns'] . '\\M')
                ->and($built->label)->toBe('configured');
        },
    );

    it('uses the replacement\'s closure binding when resolved through an interface', function (): void {
        $project = preferenceThroughBindingProject(
            "[
    'bindings' => [
        \\{ns}\\I::class => \\{ns}\\O::class,
        \\{ns}\\M::class => fn () => new \\{ns}\\M('from closure'),
    ],
]",
            ['I', 'O', 'M'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);
        $built = $app->container->get($project['ns'] . '\\I');

        expect($built::class)->toBe($project['ns'] . '\\M')
            ->and($built->label)->toBe('from closure');
    });

    it('applies the Preference through an interface when booted from the discovery cache', function (): void {
        $project = preferenceThroughBindingProject(
            "['bindings' => [\\{ns}\\I::class => \\{ns}\\O::class]]",
            ['I', 'O', 'M'],
        );
        $this->base = $project['base'];
        preferenceThroughBindingCompile($project['base']);

        $app = Application::boot($project['base']);

        expect($app->container->get(CachedDiscovery::class)->isCached())->toBeTrue()
            ->and($app->container->get($project['ns'] . '\\I')::class)->toBe($project['ns'] . '\\M');
    });

    it('builds the replacement when the replacement is bound back to the replaced class', function (): void {
        $project = preferenceThroughBindingProject(
            "['bindings' => [
    \\{ns}\\I::class => \\{ns}\\O::class,
    \\{ns}\\M::class => \\{ns}\\O::class,
]]",
            ['I', 'O', 'M'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);

        expect($app->container->get($project['ns'] . '\\I')::class)->toBe($project['ns'] . '\\M');
    });

    it('leaves an instance built by a closure binding alone', function (): void {
        $project = preferenceThroughBindingProject(
            "['bindings' => [\\{ns}\\I::class => fn () => new \\{ns}\\O()]]",
            ['I', 'O', 'M'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);

        expect($app->container->get($project['ns'] . '\\I')::class)->toBe($project['ns'] . '\\O');
    });

    it(
        'resolves a closure binding that asks the container for the replaced class to the replacement',
        function (): void {
            $project = preferenceThroughBindingProject(
                "['bindings' => [\\{ns}\\I::class => fn (\\Marko\\Core\\Container\\ContainerInterface \$container) => \$container->get(\\{ns}\\O::class)]]",
                ['I', 'O', 'M'],
            );
            $this->base = $project['base'];

            $app = Application::boot($project['base']);

            expect($app->container->get($project['ns'] . '\\I')::class)->toBe($project['ns'] . '\\M');
        },
    );

    it('resolves an interface to a Preference declared on the interface itself', function (): void {
        $project = preferenceThroughBindingProject(
            "['bindings' => [\\{ns}\\I::class => \\{ns}\\O::class]]",
            ['I', 'O', 'P'],
            [
                'P' => "use Marko\\Core\\Attributes\\Preference;\n\n#[Preference(replaces: I::class)]\nclass P implements I {}",
            ],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);

        expect($app->container->get($project['ns'] . '\\I')::class)->toBe($project['ns'] . '\\P');
    });

    it(
        'reports an interface that only a Preference provides from has()',
        function (bool $fromCache): void {
            $project = preferenceThroughBindingProject(
                '[]',
                ['I', 'P'],
                [
                    'P' => "use Marko\\Core\\Attributes\\Preference;\n\n#[Preference(replaces: I::class)]\nclass P implements I {}",
                ],
            );
            $this->base = $project['base'];

            if ($fromCache) {
                preferenceThroughBindingCompile($project['base']);
            }

            $app = Application::boot($project['base']);

            expect($app->container->get(CachedDiscovery::class)->isCached())->toBe($fromCache)
                ->and($app->container->has($project['ns'] . '\\I'))->toBeTrue()
                ->and($app->container->get($project['ns'] . '\\I')::class)->toBe($project['ns'] . '\\P');
        },
    )->with([
        'live discovery' => [false],
        'discovery cache' => [true],
    ]);

    it('ignores a closure binding on the bound class when that class has no Preference', function (): void {
        $project = preferenceThroughBindingProject(
            "[
    'bindings' => [
        \\{ns}\\I::class => \\{ns}\\O::class,
        \\{ns}\\O::class => fn () => new \\{ns}\\O('from closure'),
    ],
]",
            ['I', 'O'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);
        $built = $app->container->get($project['ns'] . '\\I');

        expect($built::class)->toBe($project['ns'] . '\\O')
            ->and($built->label)->toBe('plain');
    });

    it('runs a plugin on the replaced class after a Preference replaces it', function (): void {
        $project = preferenceThroughBindingPluginProject(
            "['bindings' => [\\{ns}\\I::class => \\{ns}\\O::class]]",
            ['I', 'O', 'M', 'OPlugin'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);

        expect($app->container->get($project['ns'] . '\\I')->name())->toBe('M+o')
            ->and($app->container->get($project['ns'] . '\\O')->name())->toBe('M+o');
    });

    it(
        'runs a plugin on the replaced class on the last replacement of a Preference chain',
        function (): void {
            $project = preferenceThroughBindingPluginProject(
                "['bindings' => [\\{ns}\\I::class => \\{ns}\\O::class]]",
                ['I', 'O', 'M', 'N', 'OPlugin'],
            );
            $this->base = $project['base'];

            $app = Application::boot($project['base']);

            expect($app->container->get($project['ns'] . '\\I')->name())->toBe('N+o')
                ->and($app->container->get($project['ns'] . '\\O')->name())->toBe('N+o');
        },
    );

    it('runs a plugin on the replaced class when booted from the discovery cache', function (): void {
        $project = preferenceThroughBindingPluginProject(
            "['bindings' => [\\{ns}\\I::class => \\{ns}\\O::class]]",
            ['I', 'O', 'M', 'OPlugin'],
        );
        $this->base = $project['base'];
        preferenceThroughBindingCompile($project['base']);

        $app = Application::boot($project['base']);

        expect($app->container->get(CachedDiscovery::class)->isCached())->toBeTrue()
            ->and($app->container->get($project['ns'] . '\\I')->name())->toBe('M+o')
            ->and($app->container->get($project['ns'] . '\\O')->name())->toBe('M+o');
    });

    it(
        'throws when a plugin targets a class whose Preference is not a subtype of it',
        function (): void {
            $project = preferenceThroughBindingPluginProject(
                "['bindings' => [\\{ns}\\I::class => \\{ns}\\O::class]]",
                ['I', 'O', 'Bad', 'OPlugin'],
            );
            $this->base = $project['base'];

            $failure = preferenceThroughBindingBootFailure($project['base']);

            expect($failure)->toBeInstanceOf(PluginException::class)
                ->and($failure->getMessage())
                ->toContain($project['ns'] . '\\OPlugin')
                ->toContain($project['ns'] . '\\O')
                ->toContain($project['ns'] . '\\Bad');
        },
    );

    it(
        'throws when a plugin targets an interface whose Preference does not implement it',
        function (): void {
            $project = preferenceThroughBindingPluginProject(
                "['bindings' => [\\{ns}\\I::class => \\{ns}\\O::class]]",
                ['I', 'O', 'Q', 'IPlugin'],
            );
            $this->base = $project['base'];

            $failure = preferenceThroughBindingBootFailure($project['base']);

            expect($failure)->toBeInstanceOf(PluginException::class)
                ->and($failure->getMessage())
                ->toContain($project['ns'] . '\\IPlugin')
                ->toContain($project['ns'] . '\\Q');
        },
    );

    it(
        'throws when a plugin on the replaced class and one on the replacement hook the same method with the same sort order',
        function (): void {
            $project = preferenceThroughBindingPluginProject(
                "['bindings' => [\\{ns}\\I::class => \\{ns}\\O::class]]",
                ['I', 'O', 'M', 'OPlugin', 'MPlugin'],
            );
            $this->base = $project['base'];

            $failure = preferenceThroughBindingBootFailure($project['base']);

            expect($failure)->toBeInstanceOf(PluginException::class)
                ->and($failure->getMessage())
                ->toContain('conflicting sort order')
                ->toContain($project['ns'] . '\\M::name()');
        },
    );

    it('runs a plugin on the interface when the bound class is replaced', function (): void {
        $project = preferenceThroughBindingPluginProject(
            "['bindings' => [\\{ns}\\I::class => \\{ns}\\O::class]]",
            ['I', 'O', 'M', 'IPlugin'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);

        expect($app->container->get($project['ns'] . '\\I')->name())->toBe('M+i');
    });

    it('runs a plugin on the replacement when resolved through an interface', function (): void {
        $project = preferenceThroughBindingPluginProject(
            "['bindings' => [\\{ns}\\I::class => \\{ns}\\O::class]]",
            ['I', 'O', 'M', 'MPlugin'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);

        expect($app->container->get($project['ns'] . '\\I')->name())->toBe('M+m');
    });

    it('runs a plugin on an interface whose Preference is a final class', function (): void {
        $project = preferenceThroughBindingPluginProject(
            "['bindings' => [\\{ns}\\I::class => \\{ns}\\O::class]]",
            ['I', 'O', 'F', 'IPlugin'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);

        expect($app->container->get($project['ns'] . '\\I')->name())->toBe('F+i');
    });
});
