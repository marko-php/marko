<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;

// All fixture names start with ROP_<Name>_. A generated class keeps its name for the whole process,
// so each test row declares classes of its own through ropDeclare().
//
// Per name: First (first()), Other (no method), Parent (first(), returns 'f'), Impl (extends Parent,
// implements First and Other) and Bound (first() only, unrelated to Impl).

class ROP_Plugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function first(
        string $result,
    ): string {
        return $result . '!';
    }
}

class ROP_CountingRegistry extends PluginRegistry
{
    public int $lookups = 0;

    public function getPluginTargets(
        string $realClass,
        array $boundClasses = [],
    ): array {
        $this->lookups++;

        return parent::getPluginTargets($realClass, $boundClasses);
    }
}

function ropDeclare(
    string $name,
): void {
    if (interface_exists("ROP_{$name}_First")) {
        return;
    }

    eval(<<<PHP
        interface ROP_{$name}_First { public function first(): string; }
        interface ROP_{$name}_Other {}
        class ROP_{$name}_Parent { public function first(): string { return 'f'; } }
        class ROP_{$name}_Impl extends ROP_{$name}_Parent implements ROP_{$name}_First, ROP_{$name}_Other {}
        class ROP_{$name}_Bound { public function first(): string { return 'b'; } }
        interface ROP_{$name}_Static { public static function make(): string; }
        final class ROP_{$name}_FinalImpl extends ROP_{$name}_Parent implements ROP_{$name}_First, ROP_{$name}_Static
        {
            public static function make(): string { return 'm'; }
        }
        class ROP_{$name}_Reserved extends ROP_{$name}_Parent implements ROP_{$name}_First
        {
            public function getPluginTarget(): string { return 'r'; }
        }
        PHP);
}

/**
 * An object of $variant: a final class, an anonymous class, or a class with a member that the
 * interceptor uses itself.
 */
function ropObject(
    string $name,
    string $variant,
): object {
    $finalImpl = "ROP_{$name}_FinalImpl";
    $reserved = "ROP_{$name}_Reserved";

    return match ($variant) {
        'final' => new $finalImpl(),
        'reserved' => new $reserved(),
        default => eval("return new class extends ROP_{$name}_Parent implements ROP_{$name}_First {};"),
    };
}

/**
 * The message of the PluginException that get() throws, or null when it throws nothing.
 */
function ropThrownMessage(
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
 * @param array<string> $targets The interfaces or classes that get a plugin on first()
 */
function ropContainer(
    array $targets,
): Container {
    $registry = new PluginRegistry();

    foreach ($targets as $target) {
        $registry->register(new PluginDefinition(
            pluginClass: ROP_Plugin::class,
            targetClass: $target,
            afterMethods: ['first' => ['pluginMethod' => 'first']],
        ));
    }

    $container = new Container();
    $container->setPluginInterceptor(
        new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
    );

    return $container;
}

describe('An object that a closure binding returns under another name', function (): void {
    it('runs the plugin of one interface on an object that a closure returns', function (
        string $bound,
        bool $isRequestedType,
    ): void {
        $name = 'OneInterface' . md5($bound);
        ropDeclare($name);
        $impl = "ROP_{$name}_Impl";
        $bound = str_replace('{name}', $name, $bound);
        $container = ropContainer(["ROP_{$name}_First"]);
        $container->bind($bound, fn (): object => new $impl());

        $service = $container->get($bound);

        expect($service)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and($service->first())->toBe('f!')
            ->and($isRequestedType ? $service instanceof $bound : true)->toBeTrue();
    })->with([
        'a parent class' => ['ROP_{name}_Parent', true],
        'an unrelated class' => ['ROP_{name}_Bound', false],
        'an interface' => ['ROP_{name}_Other', true],
        'a plain name' => ['prices', false],
    ]);

    it('returns an interceptor from a closure without running its plugins twice', function (
        string $returned,
        array $targets,
    ): void {
        $name = 'Interceptor' . md5($returned);
        ropDeclare($name);
        $bound = "ROP_{$name}_Bound";
        $container = ropContainer(array_map(
            fn (string $target): string => "ROP_{$name}_$target",
            $targets,
        ));
        $container->bind("ROP_{$name}_First", "ROP_{$name}_Impl");
        $inner = null;
        $container->bind($bound, function (Container $container) use ($name, $returned, &$inner): object {
            $inner = $container->get("ROP_{$name}_$returned");

            return $inner;
        });

        $service = $container->get($bound);

        expect($service)->toBe($inner)
            ->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and($service->first())->toBe('f!');
    })->with([
        'the plugged interface' => ['First', ['First']],
        'the class by name' => ['Impl', ['First']],
        'a class with plugins of its own' => ['Impl', ['Impl']],
    ]);

    it('throws when the interceptor of a returned object cannot be what was asked for', function (
        string $variant,
        string $bound,
        string $pluggedType,
        string $concrete,
    ): void {
        $name = 'Throws' . md5($variant . $bound);
        ropDeclare($name);
        $bound = str_replace('{name}', $name, $bound);
        $pluggedType = str_replace('{name}', $name, $pluggedType);
        $container = ropContainer([$pluggedType]);
        $container->bind($bound, fn (): object => ropObject($name, $variant));

        $message = ropThrownMessage($container, $bound);

        expect($message)->not->toBeNull()
            ->toContain(str_replace('{name}', $name, $concrete))
            ->toContain($bound)
            ->toContain($pluggedType);
    })->with([
        'a final class under its parent class' => ['final', 'ROP_{name}_Parent', 'ROP_{name}_First', 'ROP_{name}_FinalImpl'],
        'an anonymous class under its parent class' => ['anonymous', 'ROP_{name}_Parent', 'ROP_{name}_First', '@anonymous'],
        'a final class under an interface the wrapper cannot implement' => ['final', 'ROP_{name}_Static', 'ROP_{name}_First', 'ROP_{name}_FinalImpl'],
        'a class with a reserved name under its parent class' => ['reserved', 'ROP_{name}_Parent', 'ROP_{name}_Reserved', 'ROP_{name}_Reserved'],
        'a class with a reserved name under a plain name' => ['reserved', 'prices', 'ROP_{name}_Reserved', 'ROP_{name}_Reserved'],
    ]);

    it('returns a wrapper for a final class bound under a plain name', function (): void {
        $name = 'FinalPlain';
        ropDeclare($name);
        $finalImpl = "ROP_{$name}_FinalImpl";
        $container = ropContainer(["ROP_{$name}_First"]);
        $container->bind('prices', fn (): object => new $finalImpl());

        $service = $container->get('prices');

        expect($service)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->toBeInstanceOf("ROP_{$name}_First")
            ->not->toBeInstanceOf($finalImpl)
            ->and($service->first())->toBe('f!');
    });

    it('returns the object itself when its class has no plugins', function (
        string $bound,
    ): void {
        $name = 'NoPlugins' . md5($bound);
        ropDeclare($name);
        $bound = str_replace('{name}', $name, $bound);
        $container = ropContainer(["ROP_{$name}_Bound"]);
        $object = new Exception();
        $container->bind($bound, fn (): object => $object);

        expect($container->get($bound))->toBe($object);
    })->with([
        'a class' => ['ROP_{name}_Parent'],
        'a plain name' => ['prices'],
    ]);

    it('does not look up the plugins of an autowired class twice', function (): void {
        $name = 'Autowired';
        ropDeclare($name);
        $impl = "ROP_{$name}_Impl";
        $registry = new ROP_CountingRegistry();
        $container = new Container();
        $container->setPluginInterceptor(
            new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
        );

        $service = $container->get($impl);

        expect($service)->toBeInstanceOf($impl)
            ->and($registry->lookups)->toBe(1);
    });

    it('keeps one instance when the closure\'s name is a singleton', function (): void {
        $name = 'Singleton';
        ropDeclare($name);
        $impl = "ROP_{$name}_Impl";
        $bound = "ROP_{$name}_Bound";
        $container = ropContainer(["ROP_{$name}_First"]);
        $container->bind($bound, fn (): object => new $impl());
        $container->singleton($bound);

        $first = $container->get($bound);

        expect($first)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and($container->get($bound))->toBe($first);
    });

    it('runs the plugins of a class on an object that a closure returns under another name', function (): void {
        $name = 'ClassPlugins';
        ropDeclare($name);
        $impl = "ROP_{$name}_Impl";
        $bound = "ROP_{$name}_Bound";
        $container = ropContainer([$impl]);
        $container->bind($bound, fn (): object => new $impl());

        $service = $container->get($bound);

        expect($service)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->toBeInstanceOf($impl)
            ->and($service->first())->toBe('f!');
    });
});
