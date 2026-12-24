<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Contracts\ResettableInterface;
use Marko\Core\Module\DriverInspector;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModuleRepository;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;

interface DriverInspectorFileStoreInterface
{
    public function name(): string;
}

class DriverInspectorFileStore implements DriverInspectorFileStoreInterface
{
    public function name(): string
    {
        return 'file';
    }
}

class DriverInspectorFileStorePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function beforeName(): null
    {
        return null;
    }
}

/**
 * @param array<string, string> $autoload
 */
function driverInspectorModule(
    string $name,
    array $autoload,
): ModuleManifest {
    return new ModuleManifest(
        name: $name,
        version: '1.0.0',
        autoload: $autoload,
    );
}

describe('DriverInspector', function (): void {
    it('names the package and class of a driver', function (): void {
        $inspector = new DriverInspector(new ModuleRepository([
            driverInspectorModule('marko/core', ['Marko\\Core\\' => 'src/']),
        ]));

        $bound = $inspector->inspect(new Container());

        expect($bound->package)->toBe('marko/core')
            ->and($bound->class)->toBe(Container::class)
            ->and($bound->label())->toBe('marko/core (Marko\\Core\\Container\\Container)');
    });

    it('picks the module with the longest matching namespace', function (): void {
        $inspector = new DriverInspector(new ModuleRepository([
            driverInspectorModule('marko/core', ['Marko\\Core\\' => 'src/']),
            driverInspectorModule('marko/core-container', ['Marko\\Core\\Container\\' => 'src/Container/']),
        ]));

        $bound = $inspector->inspect(new Container());

        expect($bound->package)->toBe('marko/core-container');
    });

    it('names only the class when no module owns it', function (): void {
        $inspector = new DriverInspector(new ModuleRepository([
            driverInspectorModule('marko/queue', ['Marko\\Queue\\' => 'src/']),
        ]));

        $bound = $inspector->inspect(new Container());

        expect($bound->package)->toBeNull()
            ->and($bound->label())->toBe(Container::class);
    });

    it('names no package for an anonymous class and leaves its file path out of the label', function (): void {
        $driver = new class () implements ResettableInterface
        {
            public function reset(): void {}
        };
        $inspector = new DriverInspector(new ModuleRepository([
            driverInspectorModule('marko/core', ['Marko\\Core\\' => 'src/']),
        ]));

        $bound = $inspector->inspect($driver);

        expect($bound->package)->toBeNull()
            ->and($bound->label())->toBe('Marko\\Core\\Contracts\\ResettableInterface@anonymous')
            ->and(is_a($driver, $bound->class))->toBeTrue();
    });

    it('names the real class behind two nested plugin interceptors', function (): void {
        $container = new Container();
        $registry = new PluginRegistry();
        foreach ([DriverInspectorFileStoreInterface::class, DriverInspectorFileStore::class] as $targetClass) {
            $registry->register(new PluginDefinition(
                pluginClass: DriverInspectorFileStorePlugin::class,
                targetClass: $targetClass,
                beforeMethods: ['name' => ['pluginMethod' => 'beforeName']],
            ));
        }
        $generator = new InterceptorClassGenerator();
        $interceptor = new PluginInterceptor($container, $registry, $generator);
        $inner = $interceptor->createProxy(
            DriverInspectorFileStore::class,
            DriverInspectorFileStore::class,
            new DriverInspectorFileStore(),
        );
        // PluginInterceptor never nests interceptors, so the outer proxy is built by hand
        $outerClass = $generator->generateInterfaceWrapper(DriverInspectorFileStoreInterface::class, $registry);
        $outer = new $outerClass();
        $outer->initInterception($inner, [DriverInspectorFileStoreInterface::class], $container, $registry);
        $inspector = new DriverInspector(new ModuleRepository([
            driverInspectorModule('marko/store-file', ['DriverInspectorFile' => 'src/']),
        ]));

        $bound = $inspector->inspect($outer);

        expect($outer->getPluginTarget())->toBe($inner)
            ->and($inner)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and($bound->class)->toBe(DriverInspectorFileStore::class)
            ->and($bound->package)->toBe('marko/store-file');
    });

    it('names the real class behind a plugin interceptor', function (): void {
        $container = new Container();
        $registry = new PluginRegistry();
        $registry->register(new PluginDefinition(
            pluginClass: DriverInspectorFileStorePlugin::class,
            targetClass: DriverInspectorFileStoreInterface::class,
            beforeMethods: ['name' => ['pluginMethod' => 'beforeName']],
        ));
        $container->setPluginInterceptor(
            new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
        );
        $container->bind(DriverInspectorFileStoreInterface::class, DriverInspectorFileStore::class);
        $driver = $container->get(DriverInspectorFileStoreInterface::class);
        $inspector = new DriverInspector(new ModuleRepository([
            driverInspectorModule('marko/store-file', ['DriverInspectorFile' => 'src/']),
        ]));

        $bound = $inspector->inspect($driver);

        expect($driver)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and($bound->class)->toBe(DriverInspectorFileStore::class)
            ->and($bound->package)->toBe('marko/store-file');
    });
});
