<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;

// All fixture names are prefixed with BRI_. Each wrapper test has an interface of its own, because
// a generated class keeps its name for the whole process.

function briContainer(
    string $interface,
    string $concrete,
    PluginRegistry $registry,
): Container {
    $container = new Container();
    $container->setPluginInterceptor(
        new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
    );
    $container->bind($interface, $concrete);

    return $container;
}

function briLabelRegistry(
    string $interface,
): PluginRegistry {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: BRI_LabelPlugin::class,
        targetClass: $interface,
        afterMethods: ['label' => ['pluginMethod' => 'label', 'sortOrder' => 10]],
    ));

    return $registry;
}

class BRI_LabelPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function label(
        string $result,
    ): string {
        return $result . '!';
    }
}

// ---------------------------------------------------------------------------
// A by-reference parameter
// ---------------------------------------------------------------------------

interface BRI_CollectorInterface
{
    public function collect(array &$items): void;

    public function label(): string;
}

class BRI_Collector implements BRI_CollectorInterface
{
    public function collect(
        array &$items,
    ): void {
        $items[] = 'collected';
    }

    public function label(): string
    {
        return 'collector';
    }
}

it('wraps an interface that has a by-reference parameter', function (): void {
    $container = briContainer(
        BRI_CollectorInterface::class,
        BRI_Collector::class,
        briLabelRegistry(BRI_CollectorInterface::class),
    );

    $service = $container->get(BRI_CollectorInterface::class);

    expect($service)->toBeInstanceOf(BRI_CollectorInterface::class)
        ->toBeInstanceOf(PluginInterceptedInterface::class);
});

interface BRI_ChangerInterface
{
    public function push(
        array &$items,
        string $value,
    ): void;

    public function pushAll(
        string $value,
        array &...$lists,
    ): void;

    public function fill(array &$out = []): void;

    public function label(): string;
}

class BRI_Changer implements BRI_ChangerInterface
{
    public function push(
        array &$items,
        string $value,
    ): void {
        $items[] = $value;
    }

    public function pushAll(
        string $value,
        array &...$lists,
    ): void {
        foreach ($lists as &$list) {
            $list[] = $value;
        }
    }

    public function fill(
        array &$out = [],
    ): void {
        $out[] = 'filled';
    }

    public function label(): string
    {
        return 'changer';
    }
}

it('passes a change to a by-reference argument back to the caller', function (): void {
    $service = briContainer(
        BRI_ChangerInterface::class,
        BRI_Changer::class,
        briLabelRegistry(BRI_ChangerInterface::class),
    )->get(BRI_ChangerInterface::class);

    $items = ['first'];
    $service->push($items, 'second');

    $one = [];
    $two = [];
    $service->pushAll('x', $one, $two);

    $service->fill();

    expect($items)->toBe(['first', 'second'])
        ->and($one)->toBe(['x'])
        ->and($two)->toBe(['x']);
});

interface BRI_MixedInterface
{
    public function append(array &$items): void;

    public function label(): string;
}

class BRI_Mixed implements BRI_MixedInterface
{
    public function append(
        array &$items,
    ): void {
        $items[] = 'appended';
    }

    public function label(): string
    {
        return 'mixed';
    }
}

it('runs a plugin on another method of that interface', function (): void {
    $service = briContainer(
        BRI_MixedInterface::class,
        BRI_Mixed::class,
        briLabelRegistry(BRI_MixedInterface::class),
    )->get(BRI_MixedInterface::class);

    $items = [];
    $service->append($items);

    expect($service->label())->toBe('mixed!')
        ->and($items)->toBe(['appended']);
});

// ---------------------------------------------------------------------------
// A return by reference
// ---------------------------------------------------------------------------

interface BRI_ItemsInterface
{
    public function &items(): array;

    public function label(): string;
}

class BRI_Items implements BRI_ItemsInterface
{
    private array $items = ['one'];

    public function &items(): array
    {
        return $this->items;
    }

    public function label(): string
    {
        return 'items';
    }
}

it('passes on the reference of a method that returns by reference', function (): void {
    $service = briContainer(
        BRI_ItemsInterface::class,
        BRI_Items::class,
        briLabelRegistry(BRI_ItemsInterface::class),
    )->get(BRI_ItemsInterface::class);

    $notices = [];
    set_error_handler(function (int $level, string $message) use (&$notices): bool {
        $notices[] = $message;

        return true;
    });

    try {
        $items = &$service->items();
        $items[] = 'two';
    } finally {
        restore_error_handler();
    }

    expect($notices)->toBeEmpty()
        ->and($service->items())->toBe(['one', 'two']);
});
