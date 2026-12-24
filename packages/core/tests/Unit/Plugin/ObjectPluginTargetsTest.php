<?php

declare(strict_types=1);

use Marko\Core\Attributes\Plugin;
use Marko\Core\Container\Container;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\OtherPlugins;
use Marko\Core\Plugin\PluginArrangement;
use Marko\Core\Plugin\PluginArranger;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;

// All fixture names start with OPT_<Name>_. A generated class keeps its name for the whole process,
// so each test declares classes of its own through optDeclare().
//
// Every target gets a plugin class of its own, which appends its letter to the result: the result
// shows which plugins ran, how often, and in which order.

class OPT_A
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function run(
        string $result,
    ): string {
        return $result . 'a';
    }
}

#[Plugin(target: 'OPT_Replaced_Base')]
class OPT_B
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function run(
        string $result,
    ): string {
        return $result . 'b';
    }
}

#[Plugin(target: 'OPT_Replaced_Replacement')]
class OPT_C
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function run(
        string $result,
    ): string {
        return $result . 'c';
    }
}

class OPT_Stop
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function stop(): string
    {
        return 'stopped';
    }
}

class OPT_Count
{
    public static int $calls = 0;

    /** @noinspection PhpUnused - Invoked via reflection */
    public function count(): null
    {
        self::$calls++;

        return null;
    }
}

class OPT_Subject
{
    public static ?object $subject = null;

    /** @noinspection PhpUnused - Invoked via reflection */
    public function run(
        object $subject,
        string $result,
    ): string {
        self::$subject = $subject;

        return $result . 's';
    }
}

/**
 * Declare the fixtures of one test. `{n}` in the code stands for the prefix of the names.
 */
function optDeclare(
    string $name,
    string $code,
): void {
    if (!class_exists("OPT_{$name}_Declared", false)) {
        eval("class OPT_{$name}_Declared {} " . str_replace('{n}', "OPT_{$name}_", $code));
    }
}

/**
 * A container whose after plugins are given as [target, plugin class, hooked methods].
 *
 * @param list<array{string, class-string, list<string>}> $hooks
 */
function optContainer(
    array $hooks,
): Container {
    $registry = new PluginRegistry();

    foreach ($hooks as [$target, $pluginClass, $methods]) {
        $registry->register(new PluginDefinition(
            pluginClass: $pluginClass,
            targetClass: $target,
            afterMethods: array_fill_keys($methods, ['pluginMethod' => 'run']),
        ));
    }

    $container = new Container();
    $container->setPluginInterceptor(
        new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
    );

    return $container;
}

describe('Plugins on two interfaces of one object', function (): void {
    it('runs the plugins of both interfaces, whichever interface is asked for', function (
        string $asked,
    ): void {
        $name = 'Both' . $asked;
        optDeclare($name, <<<'PHP'
            interface {n}First { public function first(): string; }
            interface {n}Second { public function second(): string; }
            class {n}Impl implements {n}First, {n}Second
            {
                public function first(): string { return 'f'; }
                public function second(): string { return 's'; }
            }
            PHP);
        $container = optContainer([
            ["OPT_{$name}_First", OPT_A::class, ['first']],
            ["OPT_{$name}_Second", OPT_B::class, ['second']],
        ]);
        $container->bind("OPT_{$name}_$asked", "OPT_{$name}_Impl");

        $service = $container->get("OPT_{$name}_$asked");

        expect($service->first())->toBe('fa')
            ->and($service->second())->toBe('sb');
    })->with(['First', 'Second']);

    it('runs the plugins of both interfaces when the class is asked for', function (): void {
        $name = 'ByClass';
        optDeclare($name, <<<'PHP'
            interface {n}First { public function first(): string; }
            interface {n}Second { public function second(): string; }
            class {n}Impl implements {n}First, {n}Second
            {
                public function first(): string { return 'f'; }
                public function second(): string { return 's'; }
            }
            PHP);
        $container = optContainer([
            ["OPT_{$name}_First", OPT_A::class, ['first']],
            ["OPT_{$name}_Second", OPT_B::class, ['second']],
        ]);

        $service = $container->get("OPT_{$name}_Impl");

        expect($service)->toBeInstanceOf("OPT_{$name}_Impl")
            ->and($service->first())->toBe('fa')
            ->and($service->second())->toBe('sb');
    });

    it('runs parent interface plugins first when both hook the same method', function (): void {
        $name = 'Parents';
        optDeclare($name, <<<'PHP'
            interface {n}Base { public function first(): string; }
            interface {n}Extended extends {n}Base {}
            class {n}Impl implements {n}Extended
            {
                public function first(): string { return 'f'; }
            }
            PHP);
        // The child's plugin is registered first: the parent's still runs first
        $container = optContainer([
            ["OPT_{$name}_Extended", OPT_B::class, ['first']],
            ["OPT_{$name}_Base", OPT_A::class, ['first']],
        ]);
        $container->bind("OPT_{$name}_Extended", "OPT_{$name}_Impl");

        expect($container->get("OPT_{$name}_Extended")->first())->toBe('fab')
            ->and($container->get("OPT_{$name}_Impl")->first())->toBe('fab');
    });

    it(
        'runs the plugins of two unrelated interfaces that hook the same method, in module load order',
        function (
            string $earlier,
            string $result,
        ): void {
            $name = 'Unrelated' . $earlier;
            optDeclare($name, <<<'PHP'
                interface {n}First { public function first(): string; }
                interface {n}Second { public function first(): string; }
                class {n}Impl implements {n}First, {n}Second
                {
                    public function first(): string { return 'f'; }
                }
                PHP);
            // The plugins are registered in module load order
            $hooks = [
                ["OPT_{$name}_First", OPT_A::class, ['first']],
                ["OPT_{$name}_Second", OPT_B::class, ['first']],
            ];
            $container = optContainer($earlier === 'First' ? $hooks : array_reverse($hooks));
            $container->bind("OPT_{$name}_First", "OPT_{$name}_Impl");
            $container->bind("OPT_{$name}_Second", "OPT_{$name}_Impl");

            expect($container->get("OPT_{$name}_First")->first())->toBe($result)
                ->and($container->get("OPT_{$name}_Second")->first())->toBe($result)
                ->and($container->get("OPT_{$name}_Impl")->first())->toBe($result);
        },
    )->with([
        'the plugin of First loads first' => ['First', 'fab'],
        'the plugin of Second loads first' => ['Second', 'fba'],
    ]);

    it('still runs all plugins when the wrapper must leave a plugged interface out', function (): void {
        $name = 'LeftOut';
        optDeclare($name, <<<'PHP'
            interface {n}First { public function first(): string; }
            interface {n}Second
            {
                public static function make(): string;
                public function first(): string;
                public function second(): string;
            }
            class {n}Impl implements {n}First, {n}Second
            {
                public static function make(): string { return 'm'; }
                public function first(): string { return 'f'; }
                public function second(): string { return 's'; }
            }
            PHP);
        // Second comes first in load order, but no wrapper can be built for it
        $container = optContainer([
            ["OPT_{$name}_Second", OPT_B::class, ['first', 'second']],
            ["OPT_{$name}_First", OPT_A::class, ['first']],
        ]);
        $container->bind("OPT_{$name}_First", "OPT_{$name}_Impl");
        $container->bind('prices', fn (): object => new ("OPT_{$name}_Impl")());

        $wrapper = $container->get("OPT_{$name}_First");
        $returned = $container->get('prices');
        $subclass = $container->get("OPT_{$name}_Impl");

        expect($wrapper)->not->toBeInstanceOf("OPT_{$name}_Second")
            ->and($wrapper->first())->toBe('fba')
            ->and($returned->first())->toBe('fba')
            ->and($subclass->first())->toBe('fba')
            ->and($subclass->second())->toBe('sb');
    });
});

it('never builds a wrapper for a class that has only an order list', function (): void {
    optDeclare('ListOnly', <<<'PHP'
        interface {n}Shop
        {
            public static function make(): string;
            public function name(): string;
        }
        class {n}RealShop implements {n}Shop
        {
            public static function make(): string { return 'm'; }
            public function name(): string { return 'r'; }
        }
        class {n}Listed {}
        PHP);
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: OPT_A::class,
        targetClass: 'OPT_ListOnly_Shop',
        afterMethods: ['name' => ['pluginMethod' => 'run']],
    ));
    $registry->setArrangement(new PluginArrangement(classLists: [
        'OPT_ListOnly_Listed' => ['name' => ['after' => [OtherPlugins::class]]],
    ]));
    $container = new Container();
    $container->setPluginInterceptor(
        new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
    );
    $container->bind('OPT_ListOnly_Listed', fn (): object => new ('OPT_ListOnly_RealShop')());

    expect(fn () => $container->get('OPT_ListOnly_Listed'))
        ->toThrow(PluginException::class, 'OPT_ListOnly_Shop');
});

/**
 * A container for one interface, Shop, and the class behind it, RealShop, with a plugin on each.
 *
 * @param list<array{string, class-string, list<string>}> $hooks With `Shop` or `RealShop` as target
 */
function optShop(
    string $name,
    array $hooks = [['Shop', OPT_A::class, ['name']], ['RealShop', OPT_B::class, ['name']]],
): Container {
    optDeclare($name, <<<'PHP'
        interface {n}Shop
        {
            public function name(): string;
            public function greeting(): string;
        }
        class {n}RealShop implements {n}Shop
        {
            public function name(): string { return 'r'; }
            public function greeting(): string { return 'hi ' . $this->name(); }
        }
        PHP);
    $container = optContainer(array_map(
        fn (array $hook): array => ["OPT_{$name}_$hook[0]", $hook[1], $hook[2]],
        $hooks,
    ));
    $container->bind("OPT_{$name}_Shop", "OPT_{$name}_RealShop");

    return $container;
}

describe('Plugins on a class and on its interface', function (): void {
    it('runs class plugins when the interface is asked for', function (): void {
        $container = optShop('ClassByInterface');

        expect($container->get('OPT_ClassByInterface_Shop')->name())->toBe('rab');
    });

    it('runs interface plugins when the class is asked for', function (): void {
        $container = optShop('InterfaceByClass');

        expect($container->get('OPT_InterfaceByClass_RealShop')->name())->toBe('rab');
    });

    it('runs interface plugins before class plugins on the same method', function (): void {
        // The class plugin is registered first: the interface plugin still runs first
        $container = optShop('Order', [['RealShop', OPT_B::class, ['name']], ['Shop', OPT_A::class, ['name']]]);

        expect($container->get('OPT_Order_Shop')->name())->toBe('rab')
            ->and($container->get('OPT_Order_RealShop')->name())->toBe('rab');
    });

    it('gives a class plugin an instance of the class as subject when the interface is asked for', function (): void {
        optShop('Subject');
        $registry = new PluginRegistry();
        $registry->register(new PluginDefinition(
            pluginClass: OPT_A::class,
            targetClass: 'OPT_Subject_Shop',
            afterMethods: ['name' => ['pluginMethod' => 'run']],
        ));
        $registry->register(new PluginDefinition(
            pluginClass: OPT_Subject::class,
            targetClass: 'OPT_Subject_RealShop',
            afterMethods: ['name' => ['pluginMethod' => 'run', 'subject' => true]],
        ));
        $container = new Container();
        $container->setPluginInterceptor(
            new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
        );
        $container->bind('OPT_Subject_Shop', 'OPT_Subject_RealShop');

        $service = $container->get('OPT_Subject_Shop');

        expect($service->name())->toBe('ras')
            ->and(OPT_Subject::$subject)->toBe($service)
            ->toBeInstanceOf('OPT_Subject_RealShop');
    });

    it('runs a class plugin on a method the class calls on itself when the interface is asked for', function (): void {
        $container = optShop('SelfCall', [['Shop', OPT_A::class, ['greeting']], ['RealShop', OPT_B::class, ['name']]]);

        expect($container->get('OPT_SelfCall_Shop')->greeting())->toBe('hi rba');
    });

    it('lets a before plugin on an interface stop the call before class plugins run', function (): void {
        optShop('Stop');
        $registry = new PluginRegistry();
        $registry->register(new PluginDefinition(
            pluginClass: OPT_Stop::class,
            targetClass: 'OPT_Stop_Shop',
            beforeMethods: ['name' => ['pluginMethod' => 'stop']],
        ));
        $registry->register(new PluginDefinition(
            pluginClass: OPT_Count::class,
            targetClass: 'OPT_Stop_RealShop',
            beforeMethods: ['name' => ['pluginMethod' => 'count']],
        ));
        $container = new Container();
        $container->setPluginInterceptor(
            new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
        );
        $container->bind('OPT_Stop_Shop', 'OPT_Stop_RealShop');

        expect($container->get('OPT_Stop_Shop')->name())->toBe('stopped')
            ->and($container->get('OPT_Stop_RealShop')->name())->toBe('stopped')
            ->and(OPT_Count::$calls)->toBe(0);
    });

    it('runs the plugins of a replaced class together with those of its interfaces', function (): void {
        optDeclare('Replaced', <<<'PHP'
            interface {n}Shop { public function name(): string; }
            class {n}Base implements {n}Shop { public function name(): string { return 'r'; } }
            class {n}Replacement extends {n}Base {}
            PHP);
        $definition = fn (string $pluginClass, string $target): PluginDefinition => new PluginDefinition(
            pluginClass: $pluginClass,
            targetClass: "OPT_Replaced_$target",
            afterMethods: ['name' => ['pluginMethod' => 'run']],
        );
        $preferences = new PreferenceRegistry();
        $preferences->register('OPT_Replaced_Base', 'OPT_Replaced_Replacement');
        // Without the list, the vendor plugin on the replaced class would run before the app plugin
        $arrangement = new PluginArranger()->arrange(
            [
                new ModuleManifest(name: 'acme/shop', version: '1.0.0', source: 'vendor'),
                new ModuleManifest(name: 'app/store', version: '1.0.0', source: 'app', plugins: [
                    'OPT_Replaced_Replacement' => [
                        'name' => ['after' => [OPT_C::class, OPT_B::class, OtherPlugins::class]],
                    ],
                ]),
            ],
            [
                'acme/shop' => [$definition(OPT_A::class, 'Shop'), $definition(OPT_B::class, 'Base')],
                'app/store' => [$definition(OPT_C::class, 'Replacement')],
            ],
            $preferences,
        );
        $registry = new PluginRegistry();
        array_map($registry->register(...), $arrangement->definitions);
        $registry->setArrangement($arrangement);
        $container = new Container($preferences);
        $container->setPluginInterceptor(
            new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
        );
        $container->bind('OPT_Replaced_Shop', 'OPT_Replaced_Base');

        // The list is one of a class, so the interface plugin it does not name runs at its marker
        expect($container->get('OPT_Replaced_Shop')->name())->toBe('rcba')
            ->and($container->get('OPT_Replaced_Base')->name())->toBe('rcba')
            ->and($container->get('OPT_Replaced_Replacement')->name())->toBe('rcba');
    });

    it('refuses a class whose hooked methods cannot be overridden, whichever target hooks them', function (
        string $declaration,
    ): void {
        $name = 'Refused' . md5($declaration);
        optDeclare($name, <<<PHP
            interface {n}Shop { public function name(); }
            class {n}RealShop implements {n}Shop
            {
                $declaration
                public function other(): string { return 'o'; }
            }
            PHP);
        // Only the interface hooks name(): the class has a plugin on another method
        $container = optContainer([
            ["OPT_{$name}_Shop", OPT_A::class, ['name']],
            ["OPT_{$name}_RealShop", OPT_B::class, ['other']],
        ]);
        $container->bind("OPT_{$name}_Shop", "OPT_{$name}_RealShop");

        expect(fn () => $container->get("OPT_{$name}_Shop"))
            ->toThrow(PluginException::class, "OPT_{$name}_RealShop::name()")
            ->and(fn () => $container->get("OPT_{$name}_RealShop"))
            ->toThrow(PluginException::class, "OPT_{$name}_RealShop::name()");
    })->with([
        'a final method' => ["final public function name(): string { return 'r'; }"],
        'a method that returns by reference' => ["public function &name(): string { \$r = 'r'; return \$r; }"],
        'a method with a by-reference parameter' => ["public function name(int &\$count = 0): string { return 'r'; }"],
        'a method that never returns' => ['public function name(): never { exit; }'],
    ]);
});

/**
 * Declare a Base class and a Child of it, with a public state the tests change.
 */
function optDeclareFamily(
    string $name,
): void {
    optDeclare($name, <<<'PHP'
        class {n}Base
        {
            public string $value = 'f';
            public function first(): string { return $this->value; }
        }
        class {n}Child extends {n}Base
        {
            public function first(): string { return $this->value; }
            public function own(): string { return 'own'; }
        }
        PHP);
}

describe('Plugins for a closure binding', function (): void {
    it('runs the plugins of the bound class and of the real class for a closure binding', function (): void {
        $name = 'Family';
        optDeclareFamily($name);
        // The plugin of the real class is registered first: the bound class still comes first
        $container = optContainer([
            ["OPT_{$name}_Child", OPT_B::class, ['first']],
            ["OPT_{$name}_Base", OPT_A::class, ['first']],
        ]);
        $container->bind("OPT_{$name}_Base", fn (): object => new ("OPT_{$name}_Child")());

        expect($container->get("OPT_{$name}_Base")->first())->toBe('fab');
    });

    it('keeps the methods of the returned object when the bound class has plugins', function (): void {
        $name = 'Methods';
        optDeclareFamily($name);
        $container = optContainer([["OPT_{$name}_Base", OPT_A::class, ['first']]]);
        $container->bind("OPT_{$name}_Base", fn (): object => new ("OPT_{$name}_Child")());

        $service = $container->get("OPT_{$name}_Base");

        expect($service)->toBeInstanceOf("OPT_{$name}_Child")
            ->and($service->own())->toBe('own')
            ->and($service->first())->toBe('fa');
    });

    it('runs no plugin twice when a closure returns an interceptor', function (
        string $kind,
    ): void {
        $name = 'Twice' . $kind;
        optDeclare($name, <<<'PHP'
            interface {n}Shop { public function first(): string; }
            class {n}RealShop implements {n}Shop { public function first(): string { return 'f'; } }
            class {n}Alias {}
            PHP);
        $hooks = [["OPT_{$name}_Shop", OPT_A::class, ['first']]];

        if ($kind === 'subclass') {
            $hooks[] = ["OPT_{$name}_RealShop", OPT_B::class, ['first']];
        }

        $container = optContainer($hooks);
        $container->bind("OPT_{$name}_Shop", "OPT_{$name}_RealShop");
        $container->singleton("OPT_{$name}_Shop");
        $container->bind(
            "OPT_{$name}_Alias",
            fn (Container $container): object => $container->get("OPT_{$name}_Shop"),
        );

        $service = $container->get("OPT_{$name}_Alias");

        expect($service)->toBe($container->get("OPT_{$name}_Shop"))
            ->and($service->first())->toBe($kind === 'subclass' ? 'fab' : 'fa');
    })->with(['wrapper', 'subclass']);

    it('adds the plugins of the bound class when a closure returns an interceptor without them', function (
        string $kind,
    ): void {
        $name = 'Adds' . $kind;
        optDeclareFamily($name);
        optDeclare($name . 'Shop', str_replace(
            '{child}',
            "OPT_{$name}_Child",
            'interface {n}Shop { public function first(): string; }
            class {n}Shopping extends {child} implements {n}Shop {}',
        ));
        $real = "OPT_{$name}Shop_Shopping";
        $asked = $kind === 'wrapper' ? "OPT_{$name}Shop_Shop" : $real;
        $container = optContainer([
            ["OPT_{$name}_Base", OPT_A::class, ['first']],
            [$asked, OPT_B::class, ['first']],
        ]);
        $container->bind("OPT_{$name}Shop_Shop", $real);
        $container->singleton($asked);
        $container->bind("OPT_{$name}_Base", fn (Container $container): object => $container->get($asked));
        $inner = $container->get($asked);

        if ($kind === 'subclass') {
            $inner->value = 'changed';
        }

        $service = $container->get("OPT_{$name}_Base");

        // Interfaces come before classes, the bound class before the real one
        expect($service)->toBeInstanceOf($real)
            ->and($service->first())->toBe($kind === 'subclass' ? 'changedab' : 'fba')
            ->and($service->getPluginTarget())->toBeInstanceOf($real)
            ->not->toBeInstanceOf(PluginInterceptedInterface::class);
    })->with(['wrapper', 'subclass']);

    it('keeps the plugins of the class an interceptor was built for', function (): void {
        $name = 'Kept';
        optDeclareFamily($name);
        optDeclare($name . 'Other', str_replace('{base}', "OPT_{$name}_Base", 'class {n}Middle extends {base} {}'));
        $middle = "OPT_{$name}Other_Middle";
        $container = optContainer([
            ["OPT_{$name}_Base", OPT_A::class, ['first']],
            [$middle, OPT_B::class, ['first']],
        ]);
        // The returned interceptor runs the plugins of Middle, the object is a Child that knows no Middle
        $container->bind($middle, fn (): object => new ("OPT_{$name}_Child")());
        $container->bind(
            "OPT_{$name}_Base",
            fn (Container $container): object => $container->get($middle),
        );

        expect($container->get("OPT_{$name}_Base")->first())->toBe('fab');
    });
});
