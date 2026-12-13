<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Exceptions\PluginException;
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

class TPI_Plugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function first(
        string $result,
    ): string {
        return $result . '!';
    }

    /** @noinspection PhpUnused - Invoked via reflection */
    public function second(
        string $result,
    ): string {
        return $result . '!';
    }

    /** @noinspection PhpUnused - Invoked via reflection */
    public function third(
        string $result,
    ): string {
        return $result . '!';
    }

    /** @noinspection PhpUnused - Invoked via reflection */
    public function fourth(
        string $result,
    ): string {
        return $result . '!';
    }
}

/**
 * Declare the fixture interfaces and class of one test row.
 *
 * @param 'unrelated'|'secondExtendsFirst'|'firstExtendsSecond' $relation
 * @param bool $secondHasStaticMethod Second declares a static method, so a wrapper that is not built
 *     for it leaves it out
 * @param bool $final The class is final
 */
function tpiDeclare(
    string $name,
    string $relation = 'unrelated',
    bool $secondHasStaticMethod = false,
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
    $secondStatic = $secondHasStaticMethod ? 'public static function make(): string;' : '';
    $classStatic = $secondHasStaticMethod ? 'public static function make(): string { return "m"; }' : '';
    $implements = match ($relation) {
        'secondExtendsFirst' => "TPI_{$name}_Second",
        'firstExtendsSecond' => "TPI_{$name}_First",
        default => "TPI_{$name}_First, TPI_{$name}_Second",
    };
    $modifier = $final ? 'final ' : '';

    // Second is declared before First when First extends it
    $declarations = $relation === 'firstExtendsSecond'
        ? "$second { $secondStatic public function second(): string; } $first { public function first(): string; }"
        : "$first { public function first(): string; } $second { $secondStatic public function second(): string; }";

    eval(<<<PHP
        $declarations
        interface TPI_{$name}_Third { public function third(): string; }
        interface TPI_{$name}_Fourth { public function fourth(): string; }
        {$modifier}class TPI_{$name}_Impl implements $implements, TPI_{$name}_Third, TPI_{$name}_Fourth
        {
            $classStatic
            public function first(): string { return 'f'; }
            public function second(): string { return 's'; }
            public function third(): string { return 't'; }
            public function fourth(): string { return 'u'; }
        }
        PHP);
}

/**
 * @param array<string, string> $targets The interfaces or classes that get a plugin, each with the
 *     method it hooks
 */
function tpiRegistry(
    array $targets,
): PluginRegistry {
    $registry = new PluginRegistry();

    foreach ($targets as $target => $method) {
        $registry->register(new PluginDefinition(
            pluginClass: TPI_Plugin::class,
            targetClass: $target,
            afterMethods: [$method => ['pluginMethod' => $method, 'sortOrder' => 10]],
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
 * The message of the exception that get() throws, or null when it throws nothing.
 */
function tpiThrownMessage(
    Container $container,
    string $id,
): ?string {
    try {
        $container->get($id);
    } catch (PluginException $e) {
        return $e->getMessage();
    }

    return null;
}

/**
 * An interceptor over a new Impl, built by its own container, as a closure binding can return it.
 * The wrapper is for $interface, which has a plugin in its own registry only.
 */
function tpiInterceptorOver(
    string $name,
    string $interface,
    string $method,
): object {
    $container = tpiContainer(tpiRegistry([$interface => $method]));
    $impl = "TPI_{$name}_Impl";
    $container->bind($interface, fn (): object => new $impl());

    return $container->get($interface);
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
    it('throws when an object behind a plugged interface implements another plugged interface', function (
        string $variant,
    ): void {
        $name = 'Wrapped' . md5($variant);
        tpiDeclare($name, secondHasStaticMethod: true);
        $impl = "TPI_{$name}_Impl";
        $first = "TPI_{$name}_First";

        $targets = [$first => 'first', "TPI_{$name}_Second" => 'second'];

        if ($variant === 'a class with plugins of its own') {
            $targets[$impl] = 'first';
        }

        $container = tpiContainer(tpiRegistry($targets));

        match ($variant) {
            'an interceptor' => $container->bind($first, fn (): object => tpiInterceptorOver(
                $name,
                "TPI_{$name}_Third",
                'third',
            )),
            'two interceptors' => $container->bind($first, function () use ($name): object {
                $inner = tpiInterceptorOver($name, "TPI_{$name}_Third", 'third');
                $middle = tpiContainer(tpiRegistry(["TPI_{$name}_Fourth" => 'fourth']));
                $middle->bind("TPI_{$name}_Fourth", fn (): object => $inner);

                return $middle->get("TPI_{$name}_Fourth");
            }),
            default => $container->bind($first, $impl),
        };

        $message = tpiThrownMessage($container, $first);

        expect($message)->not->toBeNull()
            ->toContain($impl)
            ->toContain($first)
            ->toContain("TPI_{$name}_Second");
    })->with([
        'a class binding',
        'a class with plugins of its own',
        'an interceptor',
        'two interceptors',
    ]);

    it('throws when the other plugged interface extends the requested one', function (
        string $relation,
        string $binding,
    ): void {
        $name = 'Extends' . md5($relation . $binding);
        tpiDeclare($name, $relation);
        $impl = "TPI_{$name}_Impl";
        $first = "TPI_{$name}_First";
        $second = "TPI_{$name}_Second";
        $container = tpiContainer(tpiRegistry([$first => 'first', $second => 'second']));
        $container->bind(
            $first,
            $binding === 'closure' ? fn (): object => new $impl() : $impl,
        );

        $message = tpiThrownMessage($container, $first);

        expect($message)->not->toBeNull()
            ->toContain($impl)
            ->toContain($first)
            ->toContain($second);
    })->with([
        'second extends first, class binding' => ['secondExtendsFirst', 'class'],
        'second extends first, closure binding' => ['secondExtendsFirst', 'closure'],
        'first extends second, class binding' => ['firstExtendsSecond', 'class'],
        'first extends second, closure binding' => ['firstExtendsSecond', 'closure'],
    ]);

    it('throws for an object returned by a closure binding', function (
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

        $message = tpiThrownMessage($container, $first);

        expect($message)->not->toBeNull()
            ->toContain($impl)
            ->toContain($first)
            ->toContain("TPI_{$name}_Second");
    })->with([
        'a class',
        'a class with plugins of its own',
        'a final class',
    ]);

    it(
        'throws when a closure bound under a class returns an object of another class with two plugged interfaces',
        function (
            string $variant,
        ): void {
            $name = 'Another' . md5($variant);
            tpiDeclare($name, final: $variant === 'a final class');
            tpiDeclareBound($name);
            $impl = "TPI_{$name}_Impl";
            $container = tpiContainer(tpiRegistry(["TPI_{$name}_First" => 'first', "TPI_{$name}_Second" => 'second']));
            $bound = $variant === 'a class that implements one of the two'
                ? "TPI_{$name}_Implementing"
                : "TPI_{$name}_Bound";
            $container->bind($bound, $variant === 'an interceptor'
                ? fn (): object => tpiInterceptorOver($name, "TPI_{$name}_Third", 'third')
                : fn (): object => new $impl());

            $message = tpiThrownMessage($container, $bound);

            expect($message)->not->toBeNull()
                ->toContain($impl)
                ->toContain("TPI_{$name}_First")
                ->toContain("TPI_{$name}_Second");
        },
    )->with([
        'a class',
        'a class that implements one of the two',
        'a final class',
        'an interceptor',
    ]);

    it('throws when a closure bound under an interface without plugins returns such an object', function (): void {
        $name = 'UnpluggedInterface';
        tpiDeclare($name);
        $impl = "TPI_{$name}_Impl";
        $third = "TPI_{$name}_Third";
        $container = tpiContainer(tpiRegistry(["TPI_{$name}_First" => 'first', "TPI_{$name}_Second" => 'second']));
        $container->bind($third, fn (): object => new $impl());

        $message = tpiThrownMessage($container, $third);

        expect($message)->not->toBeNull()
            ->toContain($impl)
            ->toContain("TPI_{$name}_First")
            ->toContain("TPI_{$name}_Second");
    });

    it('keeps using the plugins of the bound class when that class has plugins of its own', function (): void {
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
            ->and($service->first())->toBe('f!');
    });

    it('returns an object of another class when at most one of its interfaces has plugins', function (
        array $plugged,
    ): void {
        $name = 'AtMostOne' . md5(implode(',', $plugged));
        tpiDeclare($name);
        tpiDeclareBound($name);
        $impl = "TPI_{$name}_Impl";
        $bound = "TPI_{$name}_Bound";
        $container = tpiContainer(tpiRegistry(array_combine(
            array_map(fn (string $interface): string => "TPI_{$name}_$interface", $plugged),
            array_map(strtolower(?), $plugged),
        )));
        $object = new $impl();
        $container->bind($bound, fn (): object => $object);

        expect($container->get($bound))->toBe($object);
    })->with([
        'no interface' => [[]],
        'one interface' => [['First']],
    ]);

    it('returns an object whose own class has plugins from a closure bound under another class', function (): void {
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
        $object = new $impl();
        $container->bind($bound, fn (): object => $object);

        expect($container->get($bound))->toBe($object);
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
            ->and($service->first())->toBe('f!');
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
            ->and($service->first())->toBe('f!');
    });

    it('keeps an interceptor for the same interface as it is', function (): void {
        $name = 'SameInterface';
        tpiDeclare($name);
        $first = "TPI_{$name}_First";
        $container = tpiContainer(tpiRegistry([$first => 'first']));
        $impl = "TPI_{$name}_Impl";
        $container->bind($first, fn (): object => new $impl());
        $interceptor = $container->get($first);
        $other = tpiContainer(tpiRegistry([$first => 'first', "TPI_{$name}_Second" => 'second']));
        $other->bind($first, fn (): object => $interceptor);

        expect($other->get($first))->toBe($interceptor);
    });

    it('suggests a fix that also works for a closure binding and a final class', function (): void {
        $exception = PluginException::ambiguousInterfacePlugins(
            'App\Models\User',
            ['App\Contracts\AuthInterface', 'App\Contracts\UserInterface'],
        );

        expect($exception->getSuggestion())->toContain('one of these interfaces')
            ->toContain('App\Models\User')
            ->toContain('closure')
            ->toContain('final');
    });

    it('runs plugins put on the class instead of on both interfaces', function (): void {
        $name = 'OnClass';
        tpiDeclare($name);
        $first = "TPI_{$name}_First";
        $second = "TPI_{$name}_Second";
        $impl = "TPI_{$name}_Impl";
        $registry = new PluginRegistry();
        $registry->register(new PluginDefinition(
            pluginClass: TPI_Plugin::class,
            targetClass: $impl,
            afterMethods: [
                'first' => ['pluginMethod' => 'first', 'sortOrder' => 10],
                'second' => ['pluginMethod' => 'second', 'sortOrder' => 10],
            ],
        ));
        $container = tpiContainer($registry);
        $container->bind($first, $impl);
        $container->bind($second, $impl);

        expect($container->get($first)->first())->toBe('f!')
            ->and($container->get($second)->second())->toBe('s!');
    });
});
