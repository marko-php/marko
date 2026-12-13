<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Plugin\PluginInterceptedInterface;

/**
 * Source of the fixture classes, with {ns} standing for the test's unique namespace.
 *
 * P is an interface with price(). Base implements P and returns 100, and PPlugin takes 10 off the
 * price of every P. Consumer and OtherConsumer ask for Base by name, CountedConsumer for Counted.
 *
 * @return array<string, string>
 */
function interfacePluginConcreteSources(): array
{
    return [
        'P' => "interface P\n{\n    public function price(): int;\n}",
        'Counted' => 'interface Counted extends \\Countable {}',
        'Base' => "class Base implements P\n{\n    public function price(): int\n    {\n        return 100;\n    }\n}",
        'CountedBase' => "class Base implements P, Counted\n{\n    public function price(): int\n    {\n        return 100;\n    }\n\n"
            . "    public function count(): int\n    {\n        return 3;\n    }\n}",
        'ReadonlyBase' => "readonly class Base implements P\n{\n    public function __construct(\n        private int \$amount = 100,\n    ) {}\n\n"
            . "    public function price(): int\n    {\n        return \$this->amount;\n    }\n}",
        'ReadonlyM' => "use Marko\\Core\\Attributes\\Preference;\n\n#[Preference(replaces: Base::class)]\n"
            . "readonly class M extends Base\n{\n    public function price(): int\n    {\n        return 200;\n    }\n}",
        'BasePlugin' => "use Marko\\Core\\Attributes\\After;\nuse Marko\\Core\\Attributes\\Plugin;\n\n"
            . "#[Plugin(target: Base::class)]\nclass BasePlugin\n{\n    #[After]\n    public function price(int \$result): int\n"
            . "    {\n        return \$result - 10;\n    }\n}",
        'M' => "use Marko\\Core\\Attributes\\Preference;\n\n#[Preference(replaces: Base::class)]\n"
            . "class M extends Base\n{\n    public function price(): int\n    {\n        return 200;\n    }\n}",
        'PPlugin' => "use Marko\\Core\\Attributes\\After;\nuse Marko\\Core\\Attributes\\Plugin;\n\n"
            . "#[Plugin(target: P::class)]\nclass PPlugin\n{\n    #[After]\n    public function price(int \$result): int\n"
            . "    {\n        return \$result - 10;\n    }\n}",
        'Consumer' => "class Consumer\n{\n    public function __construct(\n        public Base \$base,\n    ) {}\n}",
        'OtherConsumer' => "class OtherConsumer\n{\n    public function __construct(\n        public Base \$base,\n    ) {}\n}",
        'Named' => "interface Named\n{\n    public string \$name { get; }\n}",
        'NamedBase' => "class Base implements P, Named\n{\n    public string \$name = 'base';\n\n"
            . "    public function price(): int\n    {\n        return 100;\n    }\n}",
        'FinalNamedM' => "use Marko\\Core\\Attributes\\Preference;\n\n#[Preference(replaces: Base::class)]\n"
            . "final class M extends Base\n{\n    public string \$name = 'replacement';\n\n"
            . "    public function price(): int\n    {\n        return 200;\n    }\n}",
        'NamedConsumer' => "class NamedConsumer\n{\n    public function __construct(\n        public Named \$named,\n    ) {}\n}",
        'FinalCountedBase' => "final class Base implements P, Counted\n{\n    public function price(): int\n    {\n        return 100;\n    }\n\n"
            . "    public function count(): int\n    {\n        return 3;\n    }\n}",
        'FinalCountedM' => "use Marko\\Core\\Attributes\\Preference;\n\n#[Preference(replaces: Base::class)]\n"
            . "final class M extends Base\n{\n    public function price(): int\n    {\n        return 200;\n    }\n}",
        'CountedConsumer' => "class CountedConsumer\n{\n    public function __construct(\n        public Counted \$counted,\n    ) {}\n}",
    ];
}

/**
 * A project with one app module. The module.php source may use {ns}.
 *
 * @param array<string> $classes Keys of interfacePluginConcreteSources(), written as src/{key}.php (CountedBase as Base.php)
 * @return array{base: string, ns: string}
 */
function interfacePluginConcreteProject(
    string $moduleSource,
    array $classes,
): array {
    $id = bin2hex(random_bytes(6));
    $base = sys_get_temp_dir() . "/marko-interface-plugin-concrete-$id";
    $ns = "InterfacePluginConcrete$id";
    $sources = interfacePluginConcreteSources();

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
        $file = in_array(
            $class,
            ['CountedBase', 'FinalCountedBase', 'ReadonlyBase', 'NamedBase'],
            true,
        ) ? 'Base' : $class;
        $file = in_array($class, ['ReadonlyM', 'FinalNamedM', 'FinalCountedM'], true) ? 'M' : $file;
        file_put_contents(
            "$base/app/shop/src/$file.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace $ns;\n\n" . $sources[$class] . "\n",
        );
    }

    return ['base' => $base, 'ns' => $ns];
}

function interfacePluginConcreteCleanup(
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

describe('A plugin on an interface', function (): void {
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
            interfacePluginConcreteCleanup($this->base);
        }
    });

    it('injects a class by name when a plugin targets its interface', function (): void {
        $project = interfacePluginConcreteProject(
            "['bindings' => [\\{ns}\\P::class => \\{ns}\\Base::class]]",
            ['P', 'Base', 'PPlugin', 'Consumer'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);
        $consumer = $app->container->get($project['ns'] . '\\Consumer');

        expect($consumer->base)->toBeInstanceOf($project['ns'] . '\\Base');
    });

    it('runs the interface\'s plugin when the class is injected by name', function (): void {
        $project = interfacePluginConcreteProject(
            "['bindings' => [\\{ns}\\P::class => \\{ns}\\Base::class]]",
            ['P', 'Base', 'PPlugin', 'Consumer'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);
        $consumer = $app->container->get($project['ns'] . '\\Consumer');

        expect($consumer->base->price())->toBe(90);
    });

    it('injects a class by name when its plugged interface has no binding', function (): void {
        $project = interfacePluginConcreteProject(
            '[]',
            ['P', 'Base', 'PPlugin', 'Consumer'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);
        $consumer = $app->container->get($project['ns'] . '\\Consumer');

        expect($consumer->base)->toBeInstanceOf($project['ns'] . '\\Base')
            ->and($consumer->base->price())->toBe(90);
    });

    it('injects another interface of the class that the wrapper cannot implement', function (): void {
        $project = interfacePluginConcreteProject(
            "['bindings' => [\\{ns}\\Counted::class => \\{ns}\\Base::class]]",
            ['P', 'Counted', 'CountedBase', 'PPlugin', 'CountedConsumer'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);
        $consumer = $app->container->get($project['ns'] . '\\CountedConsumer');

        expect($consumer->counted)->toBeInstanceOf($project['ns'] . '\\Counted')
            ->toBeInstanceOf($project['ns'] . '\\Base')
            ->and(count($consumer->counted))->toBe(3)
            ->and($consumer->counted->price())->toBe(90);
    });

    it(
        'gives the replacement to a class that injects the replaced class when a plugin targets the interface',
        function (): void {
            $project = interfacePluginConcreteProject(
                '[]',
                ['P', 'Base', 'M', 'PPlugin', 'Consumer'],
            );
            $this->base = $project['base'];

            $app = Application::boot($project['base']);
            $consumer = $app->container->get($project['ns'] . '\\Consumer');

            expect($consumer->base)->toBeInstanceOf($project['ns'] . '\\M')
                ->and($consumer->base->price())->toBe(190);
        },
    );

    it('keeps one shared instance for a singleton class injected by name', function (): void {
        $project = interfacePluginConcreteProject(
            "['singletons' => [\\{ns}\\Base::class]]",
            ['P', 'Base', 'PPlugin', 'Consumer', 'OtherConsumer'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);
        $first = $app->container->get($project['ns'] . '\\Consumer');
        $second = $app->container->get($project['ns'] . '\\OtherConsumer');

        expect($first->base)->toBeInstanceOf($project['ns'] . '\\Base')
            ->and($second->base)->toBe($first->base);
    });

    it('still returns a wrapper when the plugged interface is requested', function (): void {
        $project = interfacePluginConcreteProject(
            "['bindings' => [\\{ns}\\P::class => \\{ns}\\Base::class]]",
            ['P', 'Base', 'PPlugin'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);
        $service = $app->container->get($project['ns'] . '\\P');

        expect($service)->toBeInstanceOf($project['ns'] . '\\P')
            ->toBeInstanceOf(PluginInterceptedInterface::class)
            ->not->toBeInstanceOf($project['ns'] . '\\Base')
            ->and($service->price())->toBe(90);
    });

    it('injects a readonly class by name when a plugin targets its interface', function (): void {
        $project = interfacePluginConcreteProject(
            "['bindings' => [\\{ns}\\P::class => \\{ns}\\Base::class]]",
            ['P', 'ReadonlyBase', 'PPlugin', 'Consumer'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);
        $consumer = $app->container->get($project['ns'] . '\\Consumer');

        expect($consumer->base)->toBeInstanceOf($project['ns'] . '\\Base')
            ->and($consumer->base->price())->toBe(90);
    });

    it(
        'runs a plugin on the replaced class when its readonly replacement is requested by name',
        function (): void {
            $project = interfacePluginConcreteProject(
                '[]',
                ['P', 'ReadonlyBase', 'ReadonlyM', 'BasePlugin'],
            );
            $this->base = $project['base'];

            $app = Application::boot($project['base']);
            $replacement = $app->container->get($project['ns'] . '\\M');
            $replaced = $app->container->get($project['ns'] . '\\Base');

            expect($replacement)->toBeInstanceOf($project['ns'] . '\\M')
                ->and($replacement->price())->toBe(190)
                ->and($replaced)->toBeInstanceOf($project['ns'] . '\\Base')
                ->and($replaced->price())->toBe(190);
        },
    );

    it('runs an interface plugin once when a closure binding returns the class from the container', function (): void {
        $project = interfacePluginConcreteProject(
            "['bindings' => [\\{ns}\\P::class => fn (\\Marko\\Core\\Container\\ContainerInterface \$container)"
                . ' => $container->get(\\{ns}\\Base::class)]]',
            ['P', 'Base', 'PPlugin'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);
        $service = $app->container->get($project['ns'] . '\\P');

        expect($service)->toBeInstanceOf($project['ns'] . '\\P')
            ->and($service->price())->toBe(90);
    });

    it(
        'gives a final replacement to code that declares another interface with a property',
        function (): void {
            $project = interfacePluginConcreteProject(
                "['bindings' => [\\{ns}\\Named::class => \\{ns}\\Base::class]]",
                ['P', 'Named', 'NamedBase', 'FinalNamedM', 'PPlugin', 'NamedConsumer'],
            );
            $this->base = $project['base'];

            $app = Application::boot($project['base']);
            $consumer = $app->container->get($project['ns'] . '\\NamedConsumer');
            $replaced = $app->container->get($project['ns'] . '\\Base');

            expect($consumer->named)->toBeInstanceOf($project['ns'] . '\\Named')
                ->toBeInstanceOf(PluginInterceptedInterface::class)
                ->and($consumer->named->name)->toBe('replacement')
                ->and($consumer->named->price())->toBe(190)
                ->and($replaced)->toBeInstanceOf($project['ns'] . '\\Named');
        },
    );

    it(
        'throws when a final class is requested by an interface the wrapper cannot implement',
        function (array $classes, string $class): void {
            $project = interfacePluginConcreteProject(
                "['bindings' => [\\{ns}\\Counted::class => \\{ns}\\Base::class]]",
                ['P', 'Counted', ...$classes, 'PPlugin', 'CountedConsumer'],
            );
            $this->base = $project['base'];

            $app = Application::boot($project['base']);
            $exception = null;

            try {
                $app->container->get($project['ns'] . '\\CountedConsumer');
            } catch (PluginException $caught) {
                $exception = $caught;
            }

            expect($exception)->toBeInstanceOf(PluginException::class)
                ->and($exception->getMessage())
                ->toContain($project['ns'] . '\\' . $class)
                ->toContain($project['ns'] . '\\Counted')
                ->toContain($project['ns'] . '\\P')
                ->and($exception->getSuggestion())->toContain('final');
        },
    )->with([
        'final replacement' => [['CountedBase', 'FinalCountedM'], 'M'],
        'bound final class' => [['FinalCountedBase'], 'Base'],
    ]);

    it(
        'still returns a working wrapper when only the plugged interface of that final class is requested',
        function (string $requested): void {
            $project = interfacePluginConcreteProject(
                "['bindings' => [\\{ns}\\P::class => \\{ns}\\Base::class]]",
                ['P', 'Counted', 'CountedBase', 'FinalCountedM', 'PPlugin'],
            );
            $this->base = $project['base'];

            $app = Application::boot($project['base']);
            $service = $app->container->get($project['ns'] . '\\' . $requested);

            expect($service)->toBeInstanceOf(PluginInterceptedInterface::class)
                ->toBeInstanceOf($project['ns'] . '\\P')
                ->and($service->price())->toBe(190);
        },
    )->with([
        'by the interface' => ['P'],
        'by the replaced class name' => ['Base'],
    ]);

    it(
        'runs an interface plugin on the object of a closure bound under another interface',
        function (): void {
            $project = interfacePluginConcreteProject(
                "['bindings' => [\\{ns}\\Counted::class => fn () => new \\{ns}\\Base()]]",
                ['P', 'Counted', 'CountedBase', 'PPlugin', 'CountedConsumer'],
            );
            $this->base = $project['base'];

            $app = Application::boot($project['base']);
            $consumer = $app->container->get($project['ns'] . '\\CountedConsumer');

            expect($consumer->counted)->toBeInstanceOf($project['ns'] . '\\Counted')
                ->toBeInstanceOf($project['ns'] . '\\Base')
                ->and(count($consumer->counted))->toBe(3)
                ->and($consumer->counted->price())->toBe(90);
        },
    );

    it('still returns a subclass when the class is not final', function (): void {
        $project = interfacePluginConcreteProject(
            "['bindings' => [\\{ns}\\Counted::class => \\{ns}\\Base::class]]",
            ['P', 'Counted', 'CountedBase', 'M', 'PPlugin', 'CountedConsumer'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);
        $consumer = $app->container->get($project['ns'] . '\\CountedConsumer');

        expect($consumer->counted)->toBeInstanceOf($project['ns'] . '\\M')
            ->toBeInstanceOf($project['ns'] . '\\Counted')
            ->and(count($consumer->counted))->toBe(3)
            ->and($consumer->counted->price())->toBe(190);
    });
});
