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
