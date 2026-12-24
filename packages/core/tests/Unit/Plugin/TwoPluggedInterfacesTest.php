<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;

// All fixture names start with TPI_<Name>_. A generated class keeps its name for the whole process,
// so each test row declares interfaces of its own through tpiDeclare().
//
// Per name: First (first()), Second (second()), Third (third()), Fourth (fourth()) and Impl, which
// implements all of them. Every method returns the letter of its interface.
//
// Every target gets a plugin class of its own, which appends its mark to the result: First a,
// Second b, a class c, Third d and Fourth e.

class TPI_A
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function run(
        string $result,
    ): string {
        return $result . 'a';
    }
}

class TPI_B
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function run(
        string $result,
    ): string {
        return $result . 'b';
    }
}

class TPI_C
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function run(
        string $result,
    ): string {
        return $result . 'c';
    }
}

class TPI_D
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function run(
        string $result,
    ): string {
        return $result . 'd';
    }
}

class TPI_E
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function run(
        string $result,
    ): string {
        return $result . 'e';
    }
}

/**
 * Declare the fixture interfaces and class of one test row.
 *
 * @param 'unrelated'|'secondExtendsFirst'|'firstExtendsSecond' $relation
 * @param bool $final The class is final
 */
function tpiDeclare(
    string $name,
    string $relation = 'unrelated',
    bool $final = false,
): void {
    if (interface_exists("TPI_{$name}_First")) {
        return;
    }

    $first = $relation === 'firstExtendsSecond'
        ? "interface TPI_{$name}_First extends TPI_{$name}_Second"
        : "interface TPI_{$name}_First";
    $second = $relation === 'secondExtendsFirst'
        ? "interface TPI_{$name}_Second extends TPI_{$name}_First"
        : "interface TPI_{$name}_Second";
    $implements = match ($relation) {
        'secondExtendsFirst' => "TPI_{$name}_Second",
        'firstExtendsSecond' => "TPI_{$name}_First",
        default => "TPI_{$name}_First, TPI_{$name}_Second",
    };
    $modifier = $final ? 'final ' : '';

    // Second is declared before First when First extends it
    $declarations = $relation === 'firstExtendsSecond'
        ? "$second { public function second(): string; } $first { public function first(): string; }"
        : "$first { public function first(): string; } $second { public function second(): string; }";

    eval(<<<PHP
        $declarations
        interface TPI_{$name}_Third { public function third(): string; }
        interface TPI_{$name}_Fourth { public function fourth(): string; }
        {$modifier}class TPI_{$name}_Impl implements $implements, TPI_{$name}_Third, TPI_{$name}_Fourth
        {
            public function first(): string { return 'f'; }
            public function second(): string { return 's'; }
            public function third(): string { return 't'; }
            public function fourth(): string { return 'u'; }
        }
        PHP);
}

/**
 * @param array<string, string|list<string>> $targets The interfaces or classes that get a plugin,
 *     each with the methods it hooks
 */
function tpiRegistry(
    array $targets,
): PluginRegistry {
    $registry = new PluginRegistry();

    foreach ($targets as $target => $methods) {
        $pluginClass = match (substr($target, strrpos($target, '_') + 1)) {
            'First' => TPI_A::class,
            'Second' => TPI_B::class,
            'Third' => TPI_D::class,
            'Fourth' => TPI_E::class,
            default => TPI_C::class,
        };
        $registry->register(new PluginDefinition(
            pluginClass: $pluginClass,
            targetClass: $target,
            afterMethods: array_fill_keys((array) $methods, ['pluginMethod' => 'run']),
        ));
    }

    return $registry;
}

function tpiContainer(
    PluginRegistry $registry,
): Container {
    $container = new Container();
    $container->setPluginInterceptor(
        new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
    );

    return $container;
}

/**
 * Declare the classes a closure binding is put under, for a name that tpiDeclare() has declared:
 * Bound (no interfaces), Implementing (implements First only), Parent (first()), Child (extends
 * Parent, implements First and Second) and Alias (no interfaces).
 */
function tpiDeclareBound(
    string $name,
): void {
    if (class_exists("TPI_{$name}_Bound")) {
        return;
    }

    eval(<<<PHP
        class TPI_{$name}_Bound {}
        class TPI_{$name}_Alias {}
        class TPI_{$name}_Implementing implements TPI_{$name}_First
        {
            public function first(): string { return 'f'; }
        }
        class TPI_{$name}_Parent
        {
            public function first(): string { return 'f'; }
        }
        class TPI_{$name}_Child extends TPI_{$name}_Parent implements TPI_{$name}_First, TPI_{$name}_Second
        {
            public function second(): string { return 's'; }
        }
        PHP);
}

describe('An object that implements two interfaces with plugins', function (): void {
    it('runs the plugins of both behind a plugged interface', function (
        string $variant,
    ): void {
        $name = 'Wrapped' . md5($variant);
        tpiDeclare($name);
        $impl = "TPI_{$name}_Impl";
        $first = "TPI_{$name}_First";
        $third = "TPI_{$name}_Third";
        $fourth = "TPI_{$name}_Fourth";

        $targets = [$first => 'first', "TPI_{$name}_Second" => 'second', $third => 'third', $fourth => 'fourth'];

        if ($variant === 'a class with plugins of its own') {
            $targets[$impl] = 'first';
        }

        $container = tpiContainer(tpiRegistry($targets));
        $container->bind($third, fn (): object => new $impl());
        $container->bind($fourth, fn (Container $container): object => $container->get($third));

        match ($variant) {
            'an interceptor' => $container->bind(
                $first,
                fn (Container $container): object => $container->get($third),
            ),
            'two interceptors' => $container->bind(
                $first,
                fn (Container $container): object => $container->get($fourth),
            ),
            default => $container->bind($first, $impl),
        };

        $service = $container->get($first);

        expect($service->first())->toBe($variant === 'a class with plugins of its own' ? 'fac' : 'fa')
            ->and($service->second())->toBe('sb')
            ->and($service->third())->toBe('td');
    })->with([
        'a class binding',
        'a class with plugins of its own',
        'an interceptor',
        'two interceptors',
    ]);

    it('runs the plugins of both when one extends the other', function (
        string $relation,
        string $binding,
    ): void {
        $name = 'Extends' . md5($relation . $binding);
        tpiDeclare($name, $relation);
        $impl = "TPI_{$name}_Impl";
        $first = "TPI_{$name}_First";
        $second = "TPI_{$name}_Second";
        // The child interface also hooks the method it inherits, so the order shows
        $targets = $relation === 'secondExtendsFirst'
            ? [$second => ['first', 'second'], $first => 'first']
            : [$first => ['first', 'second'], $second => 'second'];
        $container = tpiContainer(tpiRegistry($targets));
        $container->bind(
            $first,
            $binding === 'closure' ? fn (): object => new $impl() : $impl,
        );

        $service = $container->get($first);

        expect($service->first())->toBe($relation === 'secondExtendsFirst' ? 'fab' : 'fa')
            ->and($service->second())->toBe($relation === 'secondExtendsFirst' ? 'sb' : 'sba');
    })->with([
        'second extends first, class binding' => ['secondExtendsFirst', 'class'],
        'second extends first, closure binding' => ['secondExtendsFirst', 'closure'],
        'first extends second, class binding' => ['firstExtendsSecond', 'class'],
        'first extends second, closure binding' => ['firstExtendsSecond', 'closure'],
    ]);

    it('runs the plugins of both on an object returned by a closure binding', function (
        string $variant,
    ): void {
        $name = 'Closure' . md5($variant);
        tpiDeclare($name, final: $variant === 'a final class');
        $impl = "TPI_{$name}_Impl";
        $first = "TPI_{$name}_First";

        $targets = [$first => 'first', "TPI_{$name}_Second" => 'second'];

        if ($variant === 'a class with plugins of its own') {
            $targets[$impl] = 'first';
        }

        $container = tpiContainer(tpiRegistry($targets));
        $container->bind($first, fn (): object => new $impl());

        $service = $container->get($first);

        expect($service->first())->toBe($variant === 'a class with plugins of its own' ? 'fac' : 'fa')
            ->and($service->second())->toBe('sb');
    })->with([
        'a class',
        'a class with plugins of its own',
        'a final class',
    ]);

    it(
        'runs the plugins of both when a closure bound under a class returns an object of another class',
        function (
            string $variant,
        ): void {
            $name = 'Another' . md5($variant);
            tpiDeclare($name, final: $variant === 'a final class');
            tpiDeclareBound($name);
            $impl = "TPI_{$name}_Impl";
            $third = "TPI_{$name}_Third";
            $container = tpiContainer(tpiRegistry([
                "TPI_{$name}_First" => 'first',
                "TPI_{$name}_Second" => 'second',
                $third => 'third',
            ]));
            $bound = $variant === 'a class that implements one of the two'
                ? "TPI_{$name}_Implementing"
                : "TPI_{$name}_Bound";
            $container->bind($third, fn (): object => new $impl());
            $container->bind($bound, $variant === 'an interceptor'
                ? fn (Container $container): object => $container->get($third)
                : fn (): object => new $impl());

            $service = $container->get($bound);

            expect($service->first())->toBe('fa')
                ->and($service->second())->toBe('sb');
        },
    )->with([
        'a class',
        'a class that implements one of the two',
        'a final class',
        'an interceptor',
    ]);

    it('runs the plugins of both on an object bound under an interface without plugins', function (): void {
        $name = 'UnpluggedInterface';
        tpiDeclare($name);
        $impl = "TPI_{$name}_Impl";
        $third = "TPI_{$name}_Third";
        $container = tpiContainer(tpiRegistry(["TPI_{$name}_First" => 'first', "TPI_{$name}_Second" => 'second']));
        $container->bind($third, fn (): object => new $impl());

        $service = $container->get($third);

        expect($service->first())->toBe('fa')
            ->and($service->second())->toBe('sb');
    });

    it('runs the plugins of the bound class and of the interfaces of the returned object', function (): void {
        $name = 'BoundHasPlugins';
        tpiDeclare($name);
        tpiDeclareBound($name);
        $parent = "TPI_{$name}_Parent";
        $child = "TPI_{$name}_Child";
        $container = tpiContainer(tpiRegistry([
            $parent => 'first',
            "TPI_{$name}_First" => 'first',
            "TPI_{$name}_Second" => 'second',
        ]));
        $container->bind($parent, fn (): object => new $child());

        $service = $container->get($parent);

        expect($service)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and($service->first())->toBe('fac');
    });

    it('returns an object of another class when none of its interfaces has plugins', function (): void {
        $name = 'NoneHasPlugins';
        tpiDeclare($name);
        tpiDeclareBound($name);
        $impl = "TPI_{$name}_Impl";
        $bound = "TPI_{$name}_Bound";
        $container = tpiContainer(tpiRegistry([]));
        $object = new $impl();
        $container->bind($bound, fn (): object => $object);

        expect($container->get($bound))->toBe($object);
    });

    it('runs the plugin of the class of an object from a closure bound under another class', function (): void {
        $name = 'ObjectHasPlugins';
        tpiDeclare($name);
        tpiDeclareBound($name);
        $impl = "TPI_{$name}_Impl";
        $bound = "TPI_{$name}_Bound";
        $container = tpiContainer(tpiRegistry([
            "TPI_{$name}_First" => 'first',
            "TPI_{$name}_Second" => 'second',
            $impl => 'first',
        ]));
        $container->bind($bound, fn (): object => new $impl());

        $service = $container->get($bound);

        expect($service)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->toBeInstanceOf($impl)
            ->and($service->first())->toBe('fac')
            ->and($service->second())->toBe('sb');
    });

    it('returns an interceptor that already runs the plugins of a class', function (): void {
        $name = 'ClassInterceptor';
        tpiDeclare($name);
        tpiDeclareBound($name);
        $parent = "TPI_{$name}_Parent";
        $child = "TPI_{$name}_Child";
        $alias = "TPI_{$name}_Alias";
        $container = tpiContainer(tpiRegistry([
            $parent => 'first',
            "TPI_{$name}_First" => 'first',
            "TPI_{$name}_Second" => 'second',
        ]));
        $container->bind($parent, fn (): object => new $child());
        $container->bind($alias, fn (Container $container): object => $container->get($parent));

        $service = $container->get($alias);

        expect($service)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and($service->first())->toBe('fac');
    });

    it('still runs the interface\'s plugins when the class behind it has plugins too', function (): void {
        $name = 'OwnPlugins';
        tpiDeclare($name);
        $first = "TPI_{$name}_First";
        $container = tpiContainer(tpiRegistry([$first => 'first', "TPI_{$name}_Impl" => 'first']));
        $container->bind($first, "TPI_{$name}_Impl");

        $service = $container->get($first);

        expect($service)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->toBeInstanceOf($first)
            ->and($service->first())->toBe('fac');
    });

    it('keeps an interceptor for the same interface as it is', function (): void {
        $name = 'SameInterface';
        tpiDeclare($name);
        $first = "TPI_{$name}_First";
        $second = "TPI_{$name}_Second";
        $impl = "TPI_{$name}_Impl";
        $container = tpiContainer(tpiRegistry([$first => 'first']));
        $container->bind($first, fn (): object => new $impl());
        $container->singleton($first);
        $container->bind($second, fn (Container $container): object => $container->get($first));

        expect($container->get($second))->toBe($container->get($first));
    });

    it('runs plugins put on the class instead of on both interfaces', function (): void {
        $name = 'OnClass';
        tpiDeclare($name);
        $first = "TPI_{$name}_First";
        $second = "TPI_{$name}_Second";
        $impl = "TPI_{$name}_Impl";
        $container = tpiContainer(tpiRegistry([$impl => ['first', 'second']]));
        $container->bind($first, $impl);
        $container->bind($second, $impl);

        expect($container->get($first)->first())->toBe('fc')
            ->and($container->get($second)->second())->toBe('sc');
    });
});
