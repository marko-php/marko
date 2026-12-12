<?php

declare(strict_types=1);

use Marko\Core\Attributes\Subject;
use Marko\Core\Container\Container;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;

// All fixture names are prefixed with FIT_. Each interface is used by the tests of this file only,
// because a generated class keeps its name for the whole process.

function fitService(
    string $interface,
    string $concrete,
    PluginRegistry $registry,
): object {
    $container = new Container();
    $container->setPluginInterceptor(
        new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
    );
    $container->bind($interface, $concrete);

    return $container->get($interface);
}

/**
 * @param array<string, array{pluginMethod: string, sortOrder: int, subject?: bool}> $afterMethods
 */
function fitRegistry(
    string $interface,
    string $pluginClass,
    array $afterMethods,
): PluginRegistry {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: $pluginClass,
        targetClass: $interface,
        afterMethods: $afterMethods,
    ));

    return $registry;
}

class FIT_LabelPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function label(
        string $result,
    ): string {
        return $result . '!';
    }
}

class FIT_DoublePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function value(
        int $result,
    ): int {
        return $result * 2;
    }
}

class FIT_RecordPlugin
{
    public static ?object $subject = null;

    public static mixed $result = null;

    /** @noinspection PhpUnused - Invoked via reflection */
    public function record(
        #[Subject] object $subject,
        mixed $result,
    ): mixed {
        self::$subject = $subject;
        self::$result = $result;

        return $result;
    }
}

// ---------------------------------------------------------------------------
// A method that returns the target itself
// ---------------------------------------------------------------------------

interface FIT_FluentInterface
{
    public function name(string $name): static;

    public function label(): string;
}

class FIT_Fluent implements FIT_FluentInterface
{
    private string $name = 'plain';

    public function name(
        string $name,
    ): static {
        $this->name = $name;

        return $this;
    }

    public function label(): string
    {
        return $this->name;
    }
}

it('returns the same interceptor when a method of the plugged interface returns the target', function (): void {
    $service = fitService(
        FIT_FluentInterface::class,
        FIT_Fluent::class,
        fitRegistry(FIT_FluentInterface::class, FIT_LabelPlugin::class, [
            'label' => ['pluginMethod' => 'label', 'sortOrder' => 10],
        ]),
    );

    expect($service->name('first'))->toBe($service)
        ->toBeInstanceOf(PluginInterceptedInterface::class);
});

it('runs a plugin on a call chained after a fluent method', function (): void {
    $service = fitService(
        FIT_FluentInterface::class,
        FIT_Fluent::class,
        fitRegistry(FIT_FluentInterface::class, FIT_LabelPlugin::class, [
            'label' => ['pluginMethod' => 'label', 'sortOrder' => 10],
        ]),
    );

    expect($service->name('chained')->label())->toBe('chained!');
});

// ---------------------------------------------------------------------------
// A method that returns a copy of the target
// ---------------------------------------------------------------------------

interface FIT_ImmutableInterface
{
    public function withValue(int $value): static;

    public function value(): int;
}

readonly class FIT_Immutable implements FIT_ImmutableInterface
{
    public function __construct(
        private int $value = 1,
    ) {}

    public function withValue(
        int $value,
    ): static {
        return new static($value);
    }

    public function value(): int
    {
        return $this->value;
    }
}

it('wraps a copy that a static-returning method returns', function (): void {
    $service = fitService(
        FIT_ImmutableInterface::class,
        FIT_Immutable::class,
        fitRegistry(FIT_ImmutableInterface::class, FIT_DoublePlugin::class, [
            'value' => ['pluginMethod' => 'value', 'sortOrder' => 10],
        ]),
    );

    $copy = $service->withValue(5);

    expect($copy)->toBeInstanceOf(FIT_ImmutableInterface::class)
        ->toBeInstanceOf(PluginInterceptedInterface::class)
        ->not->toBe($service)
        ->and($copy->getPluginTarget())->not->toBe($service->getPluginTarget())
        ->and($copy->value())->toBe(10)
        ->and($service->value())->toBe(2);
});

// ---------------------------------------------------------------------------
// A method that returns null
// ---------------------------------------------------------------------------

interface FIT_OptionalInterface
{
    public function next(): ?static;

    public function label(): string;
}

class FIT_Optional implements FIT_OptionalInterface
{
    public function next(): ?static
    {
        return null;
    }

    public function label(): string
    {
        return 'optional';
    }
}

it('passes on null from a method that returns a nullable static', function (): void {
    $service = fitService(
        FIT_OptionalInterface::class,
        FIT_Optional::class,
        fitRegistry(FIT_OptionalInterface::class, FIT_LabelPlugin::class, [
            'label' => ['pluginMethod' => 'label', 'sortOrder' => 10],
        ]),
    );

    expect($service->next())->toBeNull();
});

// ---------------------------------------------------------------------------
// What an after plugin gets
// ---------------------------------------------------------------------------

it('gives an after plugin the interceptor as the result of a fluent method', function (): void {
    $fluent = fitService(
        FIT_FluentInterface::class,
        FIT_Fluent::class,
        fitRegistry(FIT_FluentInterface::class, FIT_RecordPlugin::class, [
            'name' => ['pluginMethod' => 'record', 'sortOrder' => 10, 'subject' => true],
        ]),
    );
    $fluent->name('recorded');

    $sameResult = FIT_RecordPlugin::$result;
    $sameSubject = FIT_RecordPlugin::$subject;

    $immutable = fitService(
        FIT_ImmutableInterface::class,
        FIT_Immutable::class,
        fitRegistry(FIT_ImmutableInterface::class, FIT_RecordPlugin::class, [
            'withValue' => ['pluginMethod' => 'record', 'sortOrder' => 10, 'subject' => true],
        ]),
    );
    $copy = $immutable->withValue(3);

    expect($sameResult)->toBe($fluent)
        ->and($sameSubject)->toBe($fluent)
        ->and(FIT_RecordPlugin::$result)->toBe($copy)
        ->and(FIT_RecordPlugin::$subject)->toBe($immutable)
        ->and($copy)->not->toBe($immutable);
});

// ---------------------------------------------------------------------------
// A by-reference method that returns static
// ---------------------------------------------------------------------------

interface FIT_ReferenceInterface
{
    public function fill(array &$items): static;

    public function &again(): static;

    public function label(): string;
}

class FIT_Reference implements FIT_ReferenceInterface
{
    public function fill(
        array &$items,
    ): static {
        $items[] = 'filled';

        return $this;
    }

    public function &again(): static
    {
        $self = $this;

        return $self;
    }

    public function label(): string
    {
        return 'reference';
    }
}

it('returns the interceptor from a by-reference method that returns static', function (
    string $method,
): void {
    $service = fitService(
        FIT_ReferenceInterface::class,
        FIT_Reference::class,
        fitRegistry(FIT_ReferenceInterface::class, FIT_LabelPlugin::class, [
            'label' => ['pluginMethod' => 'label', 'sortOrder' => 10],
        ]),
    );
    $items = [];

    $result = $method === 'fill'
        ? $service->fill($items)
        : $service->again();

    expect($result)->toBe($service)
        ->and($items)->toBe($method === 'fill' ? ['filled'] : []);
})->with([
    'a by-reference parameter' => ['fill'],
    'a by-reference return' => ['again'],
]);
