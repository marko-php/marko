<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;

// All fixture names are prefixed with IPT_. Each interface is used by the tests of this file only,
// because a generated class keeps its name for the whole process. Every interface has a describe()
// method with a plugin, so the container always builds a wrapper.

function iptService(
    string $interface,
    string $concrete,
): object {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: IPT_DescribePlugin::class,
        targetClass: $interface,
        afterMethods: ['describe' => ['pluginMethod' => 'describe', 'sortOrder' => 10]],
    ));
    $container = new Container();
    $container->setPluginInterceptor(
        new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
    );
    $container->bind($interface, $concrete);

    return $container->get($interface);
}

class IPT_DescribePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function describe(
        string $result,
    ): string {
        return $result . '!';
    }
}

// ---------------------------------------------------------------------------
// Reads and writes of a property
// ---------------------------------------------------------------------------

interface IPT_GetInterface
{
    public string $label { get; }

    public function describe(): string;
}

readonly class IPT_GetTarget implements IPT_GetInterface
{
    public function __construct(
        public string $label = 'fixed',
    ) {}

    public function describe(): string
    {
        return $this->label;
    }
}

interface IPT_SetInterface
{
    public string $label { set; }

    public function describe(): string;
}

class IPT_SetTarget implements IPT_SetInterface
{
    public string $label = 'start';

    public function describe(): string
    {
        return $this->label;
    }
}

interface IPT_BothInterface
{
    public string $label { get; set; }

    public function describe(): string;
}

class IPT_BothTarget implements IPT_BothInterface
{
    public string $label = 'start';

    public function describe(): string
    {
        return $this->label;
    }
}

it(
    'wraps an interface that has a property and passes reads and writes to the target',
    function (string $interface, string $concrete, Closure $use, mixed $expected): void {
        $service = iptService($interface, $concrete);

        expect($service)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and($service->describe())->toEndWith('!')
            ->and($use($service))->toBe($expected);
    },
)->with([
    'get only' => [
        IPT_GetInterface::class,
        IPT_GetTarget::class,
        fn (object $service): string => $service->label,
        'fixed',
    ],
    'set only' => [
        IPT_SetInterface::class,
        IPT_SetTarget::class,
        function (object $service): string {
            $service->label = 'written';

            return $service->getPluginTarget()->label;
        },
        'written',
    ],
    'get and set' => [
        IPT_BothInterface::class,
        IPT_BothTarget::class,
        function (object $service): array {
            $before = $service->label;
            $service->label = 'written';

            return [$before, $service->getPluginTarget()->label, $service->label];
        },
        ['start', 'written', 'written'],
    ],
]);

// ---------------------------------------------------------------------------
// A set hook that accepts more than the property type
// ---------------------------------------------------------------------------

interface IPT_WideInterface
{
    public string $label { get; set(string|int $value); }

    public function describe(): string;
}

class IPT_WideTarget implements IPT_WideInterface
{
    private string $stored = 'start';

    public string $label {
        get => $this->stored;
        set(string|int $value) {
            $this->stored = (string) $value;
        }
    }

    public function describe(): string
    {
        return $this->stored;
    }
}

it('accepts the wider type of a set hook', function (): void {
    $service = iptService(IPT_WideInterface::class, IPT_WideTarget::class);

    $service->label = 42;

    expect($service->getPluginTarget()->label)->toBe('42')
        ->and($service->label)->toBe('42');
});

// ---------------------------------------------------------------------------
// A property that is read by reference
// ---------------------------------------------------------------------------

interface IPT_ReferenceInterface
{
    public array $items { &get; }

    public function describe(): string;
}

class IPT_ReferenceTarget implements IPT_ReferenceInterface
{
    public array $items = [];

    public function describe(): string
    {
        return (string) count($this->items);
    }
}

it('passes on the reference of a property read by reference', function (): void {
    $service = iptService(IPT_ReferenceInterface::class, IPT_ReferenceTarget::class);

    $items = &$service->items;
    $items[] = 'added';

    expect($service->getPluginTarget()->items)->toBe(['added']);
});

// ---------------------------------------------------------------------------
// Kinds of property types, one interface each
// ---------------------------------------------------------------------------

interface IPT_SelfInterface
{
    public ?self $parent { get; }

    public function describe(): string;
}

class IPT_SelfTarget implements IPT_SelfInterface
{
    public ?IPT_SelfInterface $parent;

    public function __construct()
    {
        $this->parent = null;
    }

    public function describe(): string
    {
        return 'self';
    }
}

interface IPT_NullableInterface
{
    public ?string $note { get; }

    public function describe(): string;
}

class IPT_NullableTarget implements IPT_NullableInterface
{
    public ?string $note = 'noted';

    public function describe(): string
    {
        return 'nullable';
    }
}

interface IPT_UnionInterface
{
    public int|string $code { get; }

    public function describe(): string;
}

class IPT_UnionTarget implements IPT_UnionInterface
{
    public int|string $code = 7;

    public function describe(): string
    {
        return 'union';
    }
}

interface IPT_IntersectionInterface
{
    public (Countable&Traversable)|null $items { get; }

    public function describe(): string;
}

class IPT_IntersectionTarget implements IPT_IntersectionInterface
{
    public (Countable&Traversable)|null $items;

    public function __construct()
    {
        $this->items = new ArrayObject([1, 2]);
    }

    public function describe(): string
    {
        return 'intersection';
    }
}

interface IPT_UntypedInterface
{
    public $anything { get; }

    public function describe(): string;
}

class IPT_UntypedTarget implements IPT_UntypedInterface
{
    public $anything = 'free';

    public function describe(): string
    {
        return 'untyped';
    }
}

it(
    'declares self, nullable, union, intersection and untyped properties',
    function (string $interface, string $concrete, string $property): void {
        $service = iptService($interface, $concrete);

        expect(new ReflectionProperty($service, $property)->getType()?->__toString())
            ->toBe(new ReflectionProperty($interface, $property)->getType()?->__toString())
            ->and($service->$property)->toBe($service->getPluginTarget()->$property);
    },
)->with([
    'self' => [IPT_SelfInterface::class, IPT_SelfTarget::class, 'parent'],
    'nullable' => [IPT_NullableInterface::class, IPT_NullableTarget::class, 'note'],
    'union' => [IPT_UnionInterface::class, IPT_UnionTarget::class, 'code'],
    'intersection in a union' => [IPT_IntersectionInterface::class, IPT_IntersectionTarget::class, 'items'],
    'untyped' => [IPT_UntypedInterface::class, IPT_UntypedTarget::class, 'anything'],
]);

// ---------------------------------------------------------------------------
// Other interfaces of the target that share the properties
// ---------------------------------------------------------------------------

interface IPT_KeepParentInterface
{
    public string $label { get; }

    public function describe(): string;
}

interface IPT_KeepChildInterface extends IPT_KeepParentInterface
{
    public function extra(): string;
}

class IPT_KeepTarget implements IPT_KeepChildInterface
{
    public string $label = 'kept';

    public function describe(): string
    {
        return $this->label;
    }

    public function extra(): string
    {
        return 'extra:' . $this->label;
    }
}

it('keeps another interface that only inherits the properties of the plugged interface', function (): void {
    $service = iptService(IPT_KeepParentInterface::class, IPT_KeepTarget::class);

    expect($service)->toBeInstanceOf(IPT_KeepChildInterface::class)
        ->and($service->extra())->toBe('extra:kept')
        ->and($service->label)->toBe('kept');
});

interface IPT_ReadOnlyInterface
{
    public string $label { get; }

    public function describe(): string;
}

interface IPT_WritableInterface
{
    public string $label { get; set; }
}

interface IPT_ReadWriteChildInterface extends IPT_ReadOnlyInterface, IPT_WritableInterface {}

class IPT_ReadWriteTarget implements IPT_ReadWriteChildInterface
{
    public string $label = 'start';

    public function describe(): string
    {
        return $this->label;
    }
}

it('leaves out another interface that asks for a hook the plugged interface does not', function (): void {
    $service = iptService(IPT_ReadOnlyInterface::class, IPT_ReadWriteTarget::class);

    expect($service)->toBeInstanceOf(PluginInterceptedInterface::class)
        ->not->toBeInstanceOf(IPT_ReadWriteChildInterface::class)
        ->and($service->label)->toBe('start');
});

// ---------------------------------------------------------------------------
// Property names the interceptor uses itself
// ---------------------------------------------------------------------------

interface IPT_CollideTargetInterface
{
    public string $pluginTarget { get; set; }

    public function describe(): string;
}

class IPT_CollideTargetTarget implements IPT_CollideTargetInterface
{
    public string $pluginTarget = 'start';

    public function describe(): string
    {
        return $this->pluginTarget;
    }
}

interface IPT_CollideTargetClassInterface
{
    public string $pluginTargetClass { get; set; }

    public function describe(): string;
}

class IPT_CollideTargetClassTarget implements IPT_CollideTargetClassInterface
{
    public string $pluginTargetClass = 'start';

    public function describe(): string
    {
        return $this->pluginTargetClass;
    }
}

interface IPT_CollideContainerInterface
{
    public string $pluginContainer { get; set; }

    public function describe(): string;
}

class IPT_CollideContainerTarget implements IPT_CollideContainerInterface
{
    public string $pluginContainer = 'start';

    public function describe(): string
    {
        return $this->pluginContainer;
    }
}

interface IPT_CollideRegistryInterface
{
    public string $pluginRegistry { get; set; }

    public function describe(): string;
}

class IPT_CollideRegistryTarget implements IPT_CollideRegistryInterface
{
    public string $pluginRegistry = 'start';

    public function describe(): string
    {
        return $this->pluginRegistry;
    }
}

it(
    'wraps an interface whose property has a name the interceptor uses itself',
    function (string $interface, string $concrete, string $property): void {
        $service = iptService($interface, $concrete);
        $before = $service->$property;
        $service->$property = 'written';

        expect($service)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and($before)->toBe('start')
            ->and($service->$property)->toBe('written')
            ->and($service->getPluginTarget()->$property)->toBe('written')
            ->and($service->describe())->toBe('written!')
            ->and($service->getPluginTarget())->toBeInstanceOf($concrete)
            ->and($service->getPluginTargetClass())->toBe($interface);
    },
)->with([
    'pluginTarget' => [IPT_CollideTargetInterface::class, IPT_CollideTargetTarget::class, 'pluginTarget'],
    'pluginTargetClass' => [
        IPT_CollideTargetClassInterface::class,
        IPT_CollideTargetClassTarget::class,
        'pluginTargetClass',
    ],
    'pluginContainer' => [IPT_CollideContainerInterface::class, IPT_CollideContainerTarget::class, 'pluginContainer'],
    'pluginRegistry' => [IPT_CollideRegistryInterface::class, IPT_CollideRegistryTarget::class, 'pluginRegistry'],
]);

// ---------------------------------------------------------------------------
// Copies of the target made by a fluent method
// ---------------------------------------------------------------------------

interface IPT_FluentInterface
{
    public string $pluginTarget { get; }

    public function withValue(string $value): static;

    public function describe(): string;
}

class IPT_FluentTarget implements IPT_FluentInterface
{
    public string $pluginTarget = 'first';

    public function withValue(
        string $value,
    ): static {
        $copy = clone $this;
        $copy->pluginTarget = $value;

        return $copy;
    }

    public function describe(): string
    {
        return $this->pluginTarget;
    }
}

it(
    'keeps the property of a copy apart when the interface has a fluent method and a property named pluginTarget',
    function (): void {
        $first = iptService(IPT_FluentInterface::class, IPT_FluentTarget::class);
        $copy = $first->withValue('second');

        expect($copy)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->not->toBe($first)
            ->and($copy->pluginTarget)->toBe('second')
            ->and($copy->describe())->toBe('second!')
            ->and($first->pluginTarget)->toBe('first')
            ->and($first->describe())->toBe('first!');
    },
);

// ---------------------------------------------------------------------------
// Another kind of interceptor returned by a static method
// ---------------------------------------------------------------------------

interface IPT_KindInterface
{
    public function other(): static|IPT_KindInterface;

    public function describe(): string;
}

interface IPT_KindChildInterface extends IPT_KindInterface {}

class IPT_KindChildTarget implements IPT_KindChildInterface
{
    public function other(): static
    {
        return $this;
    }

    public function describe(): string
    {
        return 'child';
    }
}

class IPT_KindTarget implements IPT_KindInterface
{
    public function other(): static|IPT_KindInterface
    {
        return iptService(IPT_KindChildInterface::class, IPT_KindChildTarget::class);
    }

    public function describe(): string
    {
        return 'plugged';
    }
}

it('wraps another kind of interceptor that a static method returns', function (): void {
    $service = iptService(IPT_KindInterface::class, IPT_KindTarget::class);
    $result = $service->other();

    expect($result)->toBeInstanceOf(PluginInterceptedInterface::class)
        ->toBeInstanceOf(IPT_KindInterface::class)
        ->not->toBe($service)
        ->and($result->getPluginTargetClass())->toBe(IPT_KindInterface::class)
        ->and($result->describe())->toBe('child!!');
});

// ---------------------------------------------------------------------------
// Parents that declare one property with different types for reading and writing
// ---------------------------------------------------------------------------

interface IPT_NullableReadParent
{
    public ?string $text { get; }
}

interface IPT_StringWriteParent
{
    public string $text { set; }
}

interface IPT_ReadThenWriteInterface extends IPT_NullableReadParent, IPT_StringWriteParent
{
    public function describe(): string;
}

class IPT_ReadThenWriteTarget implements IPT_ReadThenWriteInterface
{
    public ?string $text = null;

    public function describe(): string
    {
        return (string) $this->text;
    }
}

interface IPT_OtherNullableReadParent
{
    public ?string $text { get; }
}

interface IPT_OtherStringWriteParent
{
    public string $text { set; }
}

interface IPT_WriteThenReadInterface extends IPT_OtherStringWriteParent, IPT_OtherNullableReadParent
{
    public function describe(): string;
}

class IPT_WriteThenReadTarget implements IPT_WriteThenReadInterface
{
    public string $text = 'start';

    public function describe(): string
    {
        return $this->text;
    }
}

it('wraps an interface whose parents declare a property with different types for reading and writing', function (
    string $interface,
    string $target,
    ?string $start,
): void {
    $service = iptService($interface, $target);

    expect($service->text)->toBe($start);

    $service->text = 'written';

    expect($service->getPluginTarget()->text)->toBe('written')
        ->and($service->text)->toBe('written');
})->with([
    'nullable read parent first' => [IPT_ReadThenWriteInterface::class, IPT_ReadThenWriteTarget::class, null],
    'write parent first' => [IPT_WriteThenReadInterface::class, IPT_WriteThenReadTarget::class, 'start'],
]);
