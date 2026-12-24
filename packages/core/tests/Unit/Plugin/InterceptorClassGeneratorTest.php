<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Plugin\AbstractInterfaceInterceptor;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Core\Plugin\PluginInterception;
use Marko\Core\Plugin\PluginRegistry;

// Test interfaces and classes
interface SampleInterface
{
    public function doSomething(): string;
}

interface ExtendedInterface extends SampleInterface
{
    public function doMore(): int;
}

interface NoParamInterface
{
    public function noParams(): string;
}

interface TypedParamInterface
{
    public function withTyped(
        string $name,
        int $count,
    ): string;
}

interface NullableParamInterface
{
    public function withNullable(?string $name): string;
}

interface DefaultParamInterface
{
    public function withDefault(string $name = 'default'): string;
}

interface VariadicParamInterface
{
    public function withVariadic(string ...$items): string;
}

interface UnionReturnInterface
{
    public function withUnionReturn(): string|int;
}

interface VoidReturnInterface
{
    public function withVoidReturn(): void;
}

class ConcreteSampleClass
{
    public function pluggedMethod(): string
    {
        return 'original';
    }

    public function unpluggedMethod(): string
    {
        return 'unplugged';
    }
}

final class FinalSampleClass
{
    public function getValue(): string
    {
        return 'final';
    }
}

readonly class ReadonlySampleClass
{
    public function __construct(
        public string $value = 'test',
    ) {}

    public function getValue(): string
    {
        return $this->value;
    }
}

// Fixtures for wrappers that also implement the concrete target's other interfaces
interface WrapPluggedInterface
{
    public function plugged(
        string $value,
    ): string;
}

interface WrapOtherInterface
{
    public function other(
        string $value,
    ): string;

    public function notify(
        string ...$tags,
    ): void;
}

interface WrapSharedInterface
{
    public function plugged(
        string $value,
    ): string;
}

interface WrapOwnPluginInterface
{
    public function own(): string;
}

class WrapConcrete implements WrapPluggedInterface, WrapOtherInterface
{
    /** @var array<string> */
    public array $notified = [];

    public function plugged(
        string $value,
    ): string {
        return 'plugged:' . $value;
    }

    public function other(
        string $value,
    ): string {
        return 'other:' . $value;
    }

    public function notify(
        string ...$tags,
    ): void {
        $this->notified = $tags;
    }
}

class WrapSharedConcrete implements WrapPluggedInterface, WrapSharedInterface
{
    public function plugged(
        string $value,
    ): string {
        return 'plugged:' . $value;
    }
}

class WrapOwnPluginConcrete implements WrapPluggedInterface, WrapOwnPluginInterface
{
    public function plugged(
        string $value,
    ): string {
        return 'plugged:' . $value;
    }

    public function own(): string
    {
        return 'own';
    }
}

class WrapPlainConcrete implements WrapPluggedInterface
{
    public function plugged(
        string $value,
    ): string {
        return 'plugged:' . $value;
    }
}

class WrapShortCircuitPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function beforeShortCircuit(): string
    {
        return 'short-circuited';
    }
}

/**
 * Build an interceptor instance from a generated interface wrapper class.
 */
function wrapInstance(
    string $wrapperClass,
    object $target,
    PluginRegistry $registry,
    ContainerInterface $container,
): object {
    $instance = new $wrapperClass();
    $instance->initInterception(
        pluginTarget: $target,
        pluginTargetClasses: [WrapPluggedInterface::class],
        pluginContainer: $container,
        pluginRegistry: $registry,
    );

    return $instance;
}

/**
 * A registry with a short-circuiting before plugin on the given interface method.
 */
function wrapRegistryShortCircuiting(
    string $targetClass,
    string $method,
): PluginRegistry {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: WrapShortCircuitPlugin::class,
        targetClass: $targetClass,
        beforeMethods: [$method => ['pluginMethod' => 'beforeShortCircuit']],
    ));

    return $registry;
}

interface WrapCountingInterface extends Countable {}

interface WrapChildOfOwnPluginInterface extends WrapOwnPluginInterface {}

class WrapChildOfOwnPluginConcrete extends WrapOwnPluginConcrete implements WrapChildOfOwnPluginInterface {}

class WrapInternalInterfacesConcrete implements WrapPluggedInterface, WrapCountingInterface, IteratorAggregate
{
    public function plugged(
        string $value,
    ): string {
        return $value;
    }

    public function count(): int
    {
        return 0;
    }

    public function getIterator(): Iterator
    {
        return new ArrayIterator([]);
    }
}

// Helper to build a PluginRegistry with a plugin for ConcreteSampleClass::pluggedMethod
function makeRegistryWithPlugin(
    string $targetClass,
    string $targetMethod,
): PluginRegistry {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: 'FakePlugin',
        targetClass: $targetClass,
        beforeMethods: [$targetMethod => ['pluginMethod' => 'before' . ucfirst($targetMethod)]],
    ));

    return $registry;
}

// ─────────────────────────────────────────────────────────────
// Interface Wrapper Strategy
// ─────────────────────────────────────────────────────────────

it('generates a class that implements both the target interface and PluginInterceptedInterface', function (): void {
    $generator = new InterceptorClassGenerator();
    $registry = new PluginRegistry();

    $className = $generator->generateInterfaceWrapper(SampleInterface::class, $registry);

    $reflection = new ReflectionClass($className);
    expect($reflection->implementsInterface(SampleInterface::class))->toBeTrue()
        ->and($reflection->implementsInterface(PluginInterceptedInterface::class))->toBeTrue();
});

it('generates methods for all interface methods with correct signatures', function (): void {
    $generator = new InterceptorClassGenerator();
    $registry = new PluginRegistry();

    $className = $generator->generateInterfaceWrapper(SampleInterface::class, $registry);

    $reflection = new ReflectionClass($className);
    expect($reflection->hasMethod('doSomething'))->toBeTrue();
});

it('generates a class initialized via initInterception rather than a generated constructor', function (): void {
    $generator = new InterceptorClassGenerator();
    $registry = new PluginRegistry();

    $code = $generator->generateInterfaceWrapperCode(SampleInterface::class, $registry);

    // No generated constructor — PluginInterceptor calls initInterception() post-construction
    expect($code)->not->toContain('public function __construct')
        ->toContain('extends \\Marko\\Core\\Plugin\\AbstractInterfaceInterceptor')
        ->and(class_uses(AbstractInterfaceInterceptor::class))->toContain(PluginInterception::class);
});

it('generates method bodies that delegate to interceptCall', function (): void {
    $generator = new InterceptorClassGenerator();
    $registry = new PluginRegistry();

    $code = $generator->generateInterfaceWrapperCode(SampleInterface::class, $registry);

    expect($code)->toContain('interceptCall');
});

it('handles methods with no parameters', function (): void {
    $generator = new InterceptorClassGenerator();
    $registry = new PluginRegistry();

    $className = $generator->generateInterfaceWrapper(NoParamInterface::class, $registry);

    $reflection = new ReflectionClass($className);
    $method = $reflection->getMethod('noParams');
    expect($method->getNumberOfParameters())->toBe(0);
});

it('handles methods with typed parameters', function (): void {
    $generator = new InterceptorClassGenerator();
    $registry = new PluginRegistry();

    $className = $generator->generateInterfaceWrapper(TypedParamInterface::class, $registry);

    $reflection = new ReflectionClass($className);
    $method = $reflection->getMethod('withTyped');
    $params = $method->getParameters();
    expect($params)->toHaveCount(2)
        ->and((string) $params[0]->getType())->toBe('string')
        ->and((string) $params[1]->getType())->toBe('int');
});

it('handles methods with nullable parameter types', function (): void {
    $generator = new InterceptorClassGenerator();
    $registry = new PluginRegistry();

    $className = $generator->generateInterfaceWrapper(NullableParamInterface::class, $registry);

    $reflection = new ReflectionClass($className);
    $method = $reflection->getMethod('withNullable');
    $params = $method->getParameters();
    expect($params[0]->allowsNull())->toBeTrue();
});

it('handles methods with default parameter values', function (): void {
    $generator = new InterceptorClassGenerator();
    $registry = new PluginRegistry();

    $className = $generator->generateInterfaceWrapper(DefaultParamInterface::class, $registry);

    $reflection = new ReflectionClass($className);
    $method = $reflection->getMethod('withDefault');
    $params = $method->getParameters();
    expect($params[0]->isOptional())->toBeTrue()
        ->and($params[0]->getDefaultValue())->toBe('default');
});

it('handles methods with variadic parameters', function (): void {
    $generator = new InterceptorClassGenerator();
    $registry = new PluginRegistry();

    $className = $generator->generateInterfaceWrapper(VariadicParamInterface::class, $registry);

    $reflection = new ReflectionClass($className);
    $method = $reflection->getMethod('withVariadic');
    $params = $method->getParameters();
    expect($params[0]->isVariadic())->toBeTrue();
});

it('handles methods with union return types', function (): void {
    $generator = new InterceptorClassGenerator();
    $registry = new PluginRegistry();

    $code = $generator->generateInterfaceWrapperCode(UnionReturnInterface::class, $registry);

    expect(str_contains($code, 'string|int')
        || str_contains($code, 'int|string'))->toBeTrue();
});

it('handles methods with void return type', function (): void {
    $generator = new InterceptorClassGenerator();
    $registry = new PluginRegistry();

    $code = $generator->generateInterfaceWrapperCode(VoidReturnInterface::class, $registry);

    // void methods should call interceptCall without return
    expect($code)->toContain('void')
        ->and($code)->not->toContain('return $this->interceptCall');
});

it('handles interfaces that extend other interfaces', function (): void {
    $generator = new InterceptorClassGenerator();
    $registry = new PluginRegistry();

    $className = $generator->generateInterfaceWrapper(ExtendedInterface::class, $registry);

    $reflection = new ReflectionClass($className);
    expect($reflection->hasMethod('doSomething'))->toBeTrue()
        ->and($reflection->hasMethod('doMore'))->toBeTrue();
});

it('returns cached class name on second call for same interface', function (): void {
    $generator = new InterceptorClassGenerator();
    $registry = new PluginRegistry();

    $first = $generator->generateInterfaceWrapper(SampleInterface::class, $registry);
    $second = $generator->generateInterfaceWrapper(SampleInterface::class, $registry);

    expect($first)->toBe($second);
});

// ─────────────────────────────────────────────────────────────
// Concrete Subclass Strategy
// ─────────────────────────────────────────────────────────────

it(
    'generates a class that extends the target concrete class and implements PluginInterceptedInterface',
    function (): void {
        $registry = makeRegistryWithPlugin(ConcreteSampleClass::class, 'pluggedMethod');
        $generator = new InterceptorClassGenerator();

        $className = $generator->generateConcreteSubclass(ConcreteSampleClass::class, $registry);

        $reflection = new ReflectionClass($className);
        expect($reflection->isSubclassOf(ConcreteSampleClass::class))->toBeTrue()
            ->and($reflection->implementsInterface(PluginInterceptedInterface::class))->toBeTrue();
    },
);

it('only overrides methods that have registered plugins', function (): void {
    $registry = makeRegistryWithPlugin(ConcreteSampleClass::class, 'pluggedMethod');
    $generator = new InterceptorClassGenerator();

    $className = $generator->generateConcreteSubclass(ConcreteSampleClass::class, $registry);

    $reflection = new ReflectionClass($className);
    // pluggedMethod should be overridden (declared in the generated class)
    expect($reflection->getMethod('pluggedMethod')->getDeclaringClass()->getName())->toBe($className)
        // unpluggedMethod should NOT be overridden (inherited from parent)
        ->and($reflection->getMethod('unpluggedMethod')->getDeclaringClass()->getName())
        ->toBe(ConcreteSampleClass::class);
});

it('generates method bodies that delegate to interceptParentCall with parent callable', function (): void {
    $registry = makeRegistryWithPlugin(ConcreteSampleClass::class, 'pluggedMethod');
    $generator = new InterceptorClassGenerator();

    $code = $generator->generateConcreteSubclassCode(ConcreteSampleClass::class, $registry);

    expect($code)->toContain('interceptParentCall');
});

it('does not generate a constructor for concrete subclasses', function (): void {
    $registry = makeRegistryWithPlugin(ConcreteSampleClass::class, 'pluggedMethod');
    $generator = new InterceptorClassGenerator();

    $code = $generator->generateConcreteSubclassCode(ConcreteSampleClass::class, $registry);

    expect($code)->not->toContain('__construct');
});

it('generates a readonly subclass for a readonly class', function (): void {
    $registry = makeRegistryWithPlugin(ReadonlySampleClass::class, 'getValue');
    $generator = new InterceptorClassGenerator();

    $className = $generator->generateConcreteSubclass(ReadonlySampleClass::class, $registry);
    $reflection = new ReflectionClass($className);

    expect($reflection->isReadOnly())->toBeTrue()
        ->and($reflection->getParentClass()->getName())->toBe(ReadonlySampleClass::class);
});

it('generates a plain subclass for a class that is not readonly', function (): void {
    $registry = makeRegistryWithPlugin(ConcreteSampleClass::class, 'pluggedMethod');
    $generator = new InterceptorClassGenerator();

    $className = $generator->generateConcreteSubclass(ConcreteSampleClass::class, $registry);
    $reflection = new ReflectionClass($className);

    expect($reflection->isReadOnly())->toBeFalse()
        ->and($reflection->getParentClass()->getName())->toBe(ConcreteSampleClass::class);
});

it('throws PluginException instead of a php fatal when target class is final', function (): void {
    $registry = new PluginRegistry();
    $generator = new InterceptorClassGenerator();

    expect(fn () => $generator->generateConcreteSubclass(FinalSampleClass::class, $registry))
        ->toThrow(
            PluginException::class,
            "Cannot create interceptor for 'FinalSampleClass': final classes cannot be extended",
        );
});

// ─────────────────────────────────────────────────────────────
// General
// ─────────────────────────────────────────────────────────────

it('generates classes with the PluginInterception trait', function (): void {
    $generator = new InterceptorClassGenerator();
    $registry = new PluginRegistry();

    $code = $generator->generateInterfaceWrapperCode(SampleInterface::class, $registry);

    expect($code)->toContain('extends \\Marko\\Core\\Plugin\\AbstractInterfaceInterceptor')
        ->and(class_uses(AbstractInterfaceInterceptor::class))->toContain(PluginInterception::class);
});

it('generates valid PHP that passes eval without errors', function (): void {
    $generator = new InterceptorClassGenerator();
    $registry = makeRegistryWithPlugin(ConcreteSampleClass::class, 'pluggedMethod');

    // These calls internally eval the code — if eval fails, an exception is thrown
    $wrapperClass = $generator->generateInterfaceWrapper(SampleInterface::class, new PluginRegistry());
    $subclassClass = $generator->generateConcreteSubclass(ConcreteSampleClass::class, $registry);

    expect(class_exists($wrapperClass))->toBeTrue()
        ->and(class_exists($subclassClass))->toBeTrue();
});

// ─────────────────────────────────────────────────────────────
// Default Value Rendering
// ─────────────────────────────────────────────────────────────

enum DefaultValueStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
}

class DefaultValueObject {}

class DefaultValueSampleClass
{
    public const string DEFAULT_ROLE = 'editor';

    private const string SECRET_DEFAULT = 'hidden';

    /**
     * @param array<string> $allow
     * @return array<string>
     */
    public function withArray(
        array $allow = ['admin'],
    ): array {
        return $allow;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function withNestedArray(
        array $options = ['strict' => true, 'roles' => ['admin', 'owner'], 'limit' => 5],
    ): array {
        return $options;
    }

    public function withQuotedString(
        string $value = 'a"b',
    ): string {
        return $value;
    }

    public function withEscapedString(
        string $value = "back\\slash'quote\0nul",
    ): string {
        return $value;
    }

    public function withFloat(
        float $ratio = 0.1,
        float $whole = 2.0,
    ): float {
        return $ratio + $whole;
    }

    public function withEnum(
        DefaultValueStatus $status = DefaultValueStatus::Inactive,
    ): DefaultValueStatus {
        return $status;
    }

    /**
     * @param array<DefaultValueStatus> $statuses
     * @return array<DefaultValueStatus>
     */
    public function withEnumArray(
        array $statuses = [DefaultValueStatus::Active, DefaultValueStatus::Inactive],
    ): array {
        return $statuses;
    }

    public function withSelfConstant(
        string $role = self::DEFAULT_ROLE,
    ): string {
        return $role;
    }

    public function withPrivateConstant(
        string $value = self::SECRET_DEFAULT,
    ): string {
        return $value;
    }

    public function withGlobalConstant(
        int $level = PHP_INT_MAX,
        string $eol = PHP_EOL,
    ): string {
        return $level . $eol;
    }

    public function withScalars(
        ?string $nothing = null,
        bool $yes = true,
        bool $no = false,
        int $negative = -5,
    ): string {
        return var_export([$nothing, $yes, $no, $negative], true);
    }
}

class DefaultValueObjectClass
{
    public function withObject(
        DefaultValueObject $object = new DefaultValueObject(),
    ): DefaultValueObject {
        return $object;
    }
}

class DefaultValueObjectInArrayClass
{
    /**
     * @param array<DefaultValueObject> $objects
     * @return array<DefaultValueObject>
     */
    public function withObjects(
        array $objects = [new DefaultValueObject()],
    ): array {
        return $objects;
    }
}

interface DefaultValueInterface
{
    public const array DEFAULT_ROLES = ['admin', 'owner'];

    /**
     * @param array<string> $roles
     * @return array<string>
     */
    public function withRoles(
        array $roles = self::DEFAULT_ROLES,
        string $quoted = 'it\'s "quoted"',
    ): array;
}

/**
 * Build a plugged subclass of DefaultValueSampleClass (no plugins run) and return a live instance.
 */
function makeDefaultValueInterceptor(
    ContainerInterface $container,
): DefaultValueSampleClass {
    $methods = [
        'withArray',
        'withNestedArray',
        'withQuotedString',
        'withEscapedString',
        'withFloat',
        'withEnum',
        'withEnumArray',
        'withSelfConstant',
        'withPrivateConstant',
        'withGlobalConstant',
        'withScalars',
    ];
    $beforeMethods = [];

    foreach ($methods as $method) {
        $beforeMethods[$method] = ['pluginMethod' => 'before' . ucfirst($method)];
    }

    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: 'FakeDefaultValuePlugin',
        targetClass: DefaultValueSampleClass::class,
        beforeMethods: $beforeMethods,
    ));

    $className = new InterceptorClassGenerator()->generateConcreteSubclass(DefaultValueSampleClass::class, $registry);

    /** @var DefaultValueSampleClass&PluginInterceptedInterface $instance */
    $instance = new $className();
    $instance->initInterception(
        pluginTarget: $instance,
        pluginTargetClasses: [DefaultValueSampleClass::class],
        pluginContainer: $container,
        // Empty registry at call time: no plugins run, so the parent receives exactly what the generated method forwards
        pluginRegistry: new PluginRegistry(),
    );

    return $instance;
}

/**
 * @return array<string, mixed>
 */
function generatedDefaults(
    string $className,
    string $method,
): array {
    $defaults = [];

    foreach (new ReflectionMethod($className, $method)->getParameters() as $param) {
        $defaults[$param->getName()] = $param->getDefaultValue();
    }

    return $defaults;
}

it('preserves non-empty array defaults in generated subclass methods', function (): void {
    $instance = makeDefaultValueInterceptor($this->createStub(ContainerInterface::class));

    expect($instance->withArray())->toBe(['admin'])
        ->and($instance->withNestedArray())->toBe(['strict' => true, 'roles' => ['admin', 'owner'], 'limit' => 5])
        ->and(generatedDefaults($instance::class, 'withArray'))->toBe(['allow' => ['admin']]);
});

it('preserves string defaults containing double quotes', function (): void {
    $instance = makeDefaultValueInterceptor($this->createStub(ContainerInterface::class));

    expect($instance->withQuotedString())->toBe('a"b');
});

it('preserves string defaults containing backslashes, single quotes and NUL bytes', function (): void {
    $instance = makeDefaultValueInterceptor($this->createStub(ContainerInterface::class));

    expect($instance->withEscapedString())->toBe("back\\slash'quote\0nul");
});

it('preserves float defaults without losing precision or type', function (): void {
    $instance = makeDefaultValueInterceptor($this->createStub(ContainerInterface::class));

    expect(generatedDefaults($instance::class, 'withFloat'))->toBe(['ratio' => 0.1, 'whole' => 2.0])
        ->and($instance->withFloat())->toBe(2.1);
});

it('preserves enum case defaults, including enums nested in arrays', function (): void {
    $instance = makeDefaultValueInterceptor($this->createStub(ContainerInterface::class));

    expect($instance->withEnum())->toBe(DefaultValueStatus::Inactive)
        ->and($instance->withEnumArray())->toBe([DefaultValueStatus::Active, DefaultValueStatus::Inactive]);
});

it('preserves class constant defaults, including self:: and private constants', function (): void {
    $instance = makeDefaultValueInterceptor($this->createStub(ContainerInterface::class));

    expect($instance->withSelfConstant())->toBe('editor')
        ->and($instance->withPrivateConstant())->toBe('hidden');
});

it('preserves global constant defaults', function (): void {
    $instance = makeDefaultValueInterceptor($this->createStub(ContainerInterface::class));

    expect($instance->withGlobalConstant())->toBe(PHP_INT_MAX . PHP_EOL);
});

it('preserves null, bool and negative int defaults', function (): void {
    $instance = makeDefaultValueInterceptor($this->createStub(ContainerInterface::class));

    expect(generatedDefaults($instance::class, 'withScalars'))
        ->toBe(['nothing' => null, 'yes' => true, 'no' => false, 'negative' => -5]);
});

it('preserves array constant and quoted string defaults in interface wrappers', function (): void {
    $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
        DefaultValueInterface::class,
        new PluginRegistry(),
    );

    expect(generatedDefaults($className, 'withRoles'))
        ->toBe(['roles' => ['admin', 'owner'], 'quoted' => 'it\'s "quoted"']);
});

it('throws PluginException at generation time when a plugged method has an object default', function (): void {
    $registry = makeRegistryWithPlugin(DefaultValueObjectClass::class, 'withObject');
    $generator = new InterceptorClassGenerator();

    expect(fn () => $generator->generateConcreteSubclassCode(DefaultValueObjectClass::class, $registry))
        ->toThrow(
            PluginException::class,
            "Cannot create interceptor for 'DefaultValueObjectClass::withObject()': parameter \$object has an object default value (DefaultValueObject)",
        );
});

it('throws PluginException at generation time when an array default contains an object', function (): void {
    $registry = makeRegistryWithPlugin(DefaultValueObjectInArrayClass::class, 'withObjects');
    $generator = new InterceptorClassGenerator();

    expect(fn () => $generator->generateConcreteSubclassCode(DefaultValueObjectInArrayClass::class, $registry))
        ->toThrow(PluginException::class, 'parameter $objects has an object default value (DefaultValueObject)');
});

// ─────────────────────────────────────────────────────────────
// Interface wrapper keeping the concrete target's other interfaces
// ─────────────────────────────────────────────────────────────

it('generates a wrapper that also implements the other interfaces of the concrete class', function (): void {
    $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
        WrapPluggedInterface::class,
        new PluginRegistry(),
        WrapConcrete::class,
    );

    expect(new ReflectionClass($className)->getInterfaceNames())
        ->toContain(WrapPluggedInterface::class)
        ->toContain(WrapOtherInterface::class)
        ->toContain(PluginInterceptedInterface::class)
        ->and(method_exists($className, 'other'))->toBeTrue()
        ->and(method_exists($className, 'plugged'))->toBeTrue();
});

it('delegates a method of another interface straight to the target without running plugins', function (): void {
    $registry = wrapRegistryShortCircuiting(WrapPluggedInterface::class, 'plugged');
    $container = $this->createStub(ContainerInterface::class);
    $container->method('get')->willReturn(new WrapShortCircuitPlugin());
    $target = new WrapConcrete();

    $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
        WrapPluggedInterface::class,
        $registry,
        WrapConcrete::class,
    );
    $wrapper = wrapInstance($className, $target, $registry, $container);

    /** @var WrapOtherInterface $wrapper */
    $result = $wrapper->other('x');
    $wrapper->notify('a', 'b');

    expect($result)->toBe('other:x')
        ->and($target->notified)->toBe(['a', 'b']);
});

it(
    'generates a method declared by the plugged interface and another interface once, as a plugged method',
    function (): void {
        $registry = wrapRegistryShortCircuiting(WrapPluggedInterface::class, 'plugged');
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturn(new WrapShortCircuitPlugin());

        $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
            WrapPluggedInterface::class,
            $registry,
            WrapSharedConcrete::class,
        );
        $wrapper = wrapInstance($className, new WrapSharedConcrete(), $registry, $container);

        /** @var WrapSharedInterface $wrapper */
        expect($wrapper)->toBeInstanceOf(WrapSharedInterface::class)
            ->and($wrapper->plugged('x'))->toBe('short-circuited');
    },
);

it('leaves out another interface that has plugins of its own', function (): void {
    $registry = wrapRegistryShortCircuiting(WrapOwnPluginInterface::class, 'own');

    $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
        WrapPluggedInterface::class,
        $registry,
        WrapOwnPluginConcrete::class,
    );

    expect(new ReflectionClass($className)->getInterfaceNames())
        ->toContain(WrapPluggedInterface::class)
        ->not->toContain(WrapOwnPluginInterface::class);
});

it('leaves out PHP internal interfaces and interfaces that extend them', function (): void {
    $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
        WrapPluggedInterface::class,
        new PluginRegistry(),
        WrapInternalInterfacesConcrete::class,
    );

    expect(array_values(new ReflectionClass($className)->getInterfaceNames()))
        ->toBe([WrapPluggedInterface::class, PluginInterceptedInterface::class]);
});

it('leaves out another interface whose parent has plugins of its own', function (): void {
    $registry = wrapRegistryShortCircuiting(WrapOwnPluginInterface::class, 'own');

    $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
        WrapPluggedInterface::class,
        $registry,
        WrapChildOfOwnPluginConcrete::class,
    );

    expect(array_values(new ReflectionClass($className)->getInterfaceNames()))
        ->toBe([WrapPluggedInterface::class, PluginInterceptedInterface::class]);
});

it(
    'generates the same code and class name as today when the concrete class has no other interface',
    function (): void {
        $generator = new InterceptorClassGenerator();
        $registry = new PluginRegistry();

        $codeToday = $generator->generateInterfaceWrapperCode(WrapPluggedInterface::class, $registry);
        $codeWithConcrete = $generator->generateInterfaceWrapperCode(
            WrapPluggedInterface::class,
            $registry,
            concreteClass: WrapPlainConcrete::class,
        );
        $classToday = $generator->generateInterfaceWrapper(WrapPluggedInterface::class, $registry);
        $classWithConcrete = new InterceptorClassGenerator()->generateInterfaceWrapper(
            WrapPluggedInterface::class,
            $registry,
            concreteClass: WrapPlainConcrete::class,
        );

        expect($codeWithConcrete)->toBe($codeToday)
            ->and($classWithConcrete)->toBe($classToday);
    },
);

it(
    'names wrappers by their emitted interfaces, so different interface sets get different classes and an anonymous concrete class works',
    function (): void {
        $generator = new InterceptorClassGenerator();
        $registry = new PluginRegistry();
        $anonymous = new class () implements
            WrapPluggedInterface,
            WrapOtherInterface
        {
            public function plugged(
                string $value,
            ): string {
                return $value;
            }

            public function other(
                string $value,
            ): string {
                return $value;
            }

            public function notify(
                string ...$tags,
            ): void {}
        };

        $withOther = $generator->generateInterfaceWrapper(WrapPluggedInterface::class, $registry, WrapConcrete::class);
        $withOwn = $generator->generateInterfaceWrapper(
            WrapPluggedInterface::class,
            $registry,
            WrapOwnPluginConcrete::class,
        );
        $plain = $generator->generateInterfaceWrapper(
            WrapPluggedInterface::class,
            $registry,
            WrapPlainConcrete::class,
        );
        $forAnonymous = $generator->generateInterfaceWrapper(
            WrapPluggedInterface::class,
            $registry,
            $anonymous::class,
        );

        expect($withOther)->not->toBe($withOwn)
            ->and($withOther)->not->toBe($plain)
            ->and($withOwn)->not->toBe($plain)
            ->and($forAnonymous)->toBe($withOther)
            ->and(new ReflectionClass($withOwn)->implementsInterface(WrapOwnPluginInterface::class))->toBeTrue()
            ->and(new ReflectionClass($withOwn)->implementsInterface(WrapOtherInterface::class))->toBeFalse()
            ->and(new ReflectionClass($forAnonymous)->implementsInterface(WrapOtherInterface::class))->toBeTrue()
            ->and($forAnonymous)->not->toContain('class@anonymous');
    },
);

// ─────────────────────────────────────────────────────────────
// Exact signatures for the other interfaces' methods
// ─────────────────────────────────────────────────────────────

interface WrapSigRefInterface
{
    public function fill(
        array &$bucket,
        string $label = 'x',
        int &...$counters,
    ): void;
}

class WrapSigRefConcrete implements WrapPluggedInterface, WrapSigRefInterface
{
    public function plugged(
        string $value,
    ): string {
        return $value;
    }

    public function fill(
        array &$bucket,
        string $label = 'x',
        int &...$counters,
    ): void {
        $bucket[] = $label;

        foreach ($counters as &$counter) {
            $counter++;
        }
    }
}

/**
 * Build a wrapper for WrapPluggedInterface around the target, keeping the target's other interfaces.
 */
function wrapSigWrapper(
    object $target,
    ContainerInterface $container,
): object {
    $registry = new PluginRegistry();
    $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
        WrapPluggedInterface::class,
        $registry,
        $target::class,
    );

    return wrapInstance($className, $target, $registry, $container);
}

it('keeps by-reference, variadic and default parameters of another interface\'s methods', function (): void {
    $wrapper = wrapSigWrapper(new WrapSigRefConcrete(), $this->createStub(ContainerInterface::class));
    $bucket = [];
    $first = 1;
    $second = 10;

    /** @var WrapSigRefInterface $wrapper */
    $wrapper->fill($bucket, 'a', $first, $second);
    $wrapper->fill($bucket);

    expect($bucket)->toBe(['a', 'x'])
        ->and($first)->toBe(2)
        ->and($second)->toBe(11);
});

interface WrapSigSelfInterface
{
    public function merge(
        self|int $other,
    ): ?self;
}

class WrapSigSelfConcrete implements WrapPluggedInterface, WrapSigSelfInterface
{
    public function plugged(
        string $value,
    ): string {
        return $value;
    }

    public function merge(
        WrapSigSelfInterface|int $other,
    ): ?WrapSigSelfInterface {
        return $other instanceof WrapSigSelfInterface ? $other : null;
    }
}

it('renders self in another interface\'s method as that interface', function (): void {
    $wrapper = wrapSigWrapper(new WrapSigSelfConcrete(), $this->createStub(ContainerInterface::class));
    $other = new WrapSigSelfConcrete();

    /** @var WrapSigSelfInterface $wrapper */
    expect($wrapper->merge($other))->toBe($other)
        ->and($wrapper->merge(3))->toBeNull();
});

interface WrapSigNeverInterface
{
    public function abort(
        string $reason,
    ): never;
}

class WrapSigNeverConcrete implements WrapPluggedInterface, WrapSigNeverInterface
{
    public function plugged(
        string $value,
    ): string {
        return $value;
    }

    public function abort(
        string $reason,
    ): never {
        throw new RuntimeException($reason);
    }
}

it('delegates a never-returning method of another interface', function (): void {
    $wrapper = wrapSigWrapper(new WrapSigNeverConcrete(), $this->createStub(ContainerInterface::class));

    /** @var WrapSigNeverInterface $wrapper */
    expect(fn () => $wrapper->abort('stop'))->toThrow(RuntimeException::class, 'stop');
});

interface WrapSigStaticMethodInterface
{
    public static function make(): string;
}

interface WrapSigStaticReturnInterface
{
    public function fluent(): static;
}

interface WrapSigReferenceReturnInterface
{
    public function &items(): array;
}

interface WrapSigObjectDefaultInterface
{
    public function with(
        object $subject = new stdClass(),
    ): object;
}

interface WrapSigReservedNameInterface
{
    public function getPluginTarget(): object;
}

interface WrapSigReservedCaseInterface
{
    public function GETPLUGINTARGET(): object;
}

abstract class WrapSigBaseConcrete implements WrapPluggedInterface
{
    public function plugged(
        string $value,
    ): string {
        return $value;
    }
}

class WrapSigStaticMethodConcrete extends WrapSigBaseConcrete implements WrapSigStaticMethodInterface
{
    public static function make(): string
    {
        return 'made';
    }
}

class WrapSigStaticReturnConcrete extends WrapSigBaseConcrete implements WrapSigStaticReturnInterface
{
    public function fluent(): static
    {
        return $this;
    }
}

class WrapSigReferenceReturnConcrete extends WrapSigBaseConcrete implements WrapSigReferenceReturnInterface
{
    /** @var array<string> */
    private array $items = [];

    public function &items(): array
    {
        return $this->items;
    }
}

class WrapSigObjectDefaultConcrete extends WrapSigBaseConcrete implements WrapSigObjectDefaultInterface
{
    public function with(
        object $subject = new stdClass(),
    ): object {
        return $subject;
    }
}

class WrapSigReservedNameConcrete extends WrapSigBaseConcrete implements WrapSigReservedNameInterface
{
    public function getPluginTarget(): object
    {
        return $this;
    }
}

class WrapSigReservedCaseConcrete extends WrapSigBaseConcrete implements WrapSigReservedCaseInterface
{
    public function GETPLUGINTARGET(): object
    {
        return $this;
    }
}

it('leaves out another interface whose methods it cannot reproduce', function (string $concrete): void {
    $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
        WrapPluggedInterface::class,
        new PluginRegistry(),
        $concrete,
    );

    expect(array_values(new ReflectionClass($className)->getInterfaceNames()))
        ->toBe([WrapPluggedInterface::class, PluginInterceptedInterface::class]);
})->with([
    'static method' => [WrapSigStaticMethodConcrete::class],
    'static return' => [WrapSigStaticReturnConcrete::class],
    'return by reference' => [WrapSigReferenceReturnConcrete::class],
    'object default' => [WrapSigObjectDefaultConcrete::class],
    'reserved method name' => [WrapSigReservedNameConcrete::class],
    'reserved method name in other case' => [WrapSigReservedCaseConcrete::class],
]);

interface WrapSigClashInterface
{
    public function plugged(
        int|string $value,
    ): string;
}

class WrapSigClashConcrete implements WrapPluggedInterface, WrapSigClashInterface
{
    public function plugged(
        int|string $value,
    ): string {
        return 'plugged:' . $value;
    }
}

interface WrapSigAlphaInterface
{
    public function shared(
        string $value,
    ): string;
}

interface WrapSigBetaInterface
{
    public function shared(
        int $value,
    ): string;
}

class WrapSigSharedMethodConcrete extends WrapSigBaseConcrete implements WrapSigAlphaInterface, WrapSigBetaInterface
{
    public function shared(
        int|string $value,
    ): string {
        return 'shared:' . $value;
    }
}

interface WrapSigFirstConstantInterface
{
    public const string LABEL = 'label';
}

interface WrapSigSecondConstantInterface
{
    public const string LABEL = 'label';
}

class WrapSigSharedConstantConcrete extends WrapSigBaseConcrete implements
    WrapSigFirstConstantInterface,
    WrapSigSecondConstantInterface
{
    public const string LABEL = 'label';
}

it(
    'leaves out the second of two other interfaces that declare the same method with different signatures, or the same constant',
    function (string $concrete, string $kept, string $dropped): void {
        $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
            WrapPluggedInterface::class,
            new PluginRegistry(),
            $concrete,
        );

        expect(array_values(new ReflectionClass($className)->getInterfaceNames()))
            ->toBe([WrapPluggedInterface::class, $kept, PluginInterceptedInterface::class])
            ->not->toContain($dropped);
    },
)->with([
    'same method' => [WrapSigSharedMethodConcrete::class, WrapSigAlphaInterface::class, WrapSigBetaInterface::class],
    'same constant' => [
        WrapSigSharedConstantConcrete::class,
        WrapSigFirstConstantInterface::class,
        WrapSigSecondConstantInterface::class,
    ],
]);

it('leaves out another interface that declares a plugged method with a different signature', function (): void {
    $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
        WrapPluggedInterface::class,
        new PluginRegistry(),
        WrapSigClashConcrete::class,
    );

    expect(array_values(new ReflectionClass($className)->getInterfaceNames()))
        ->toBe([WrapPluggedInterface::class, PluginInterceptedInterface::class]);
});

interface WrapPropReadInterface
{
    public string $label { get; }
}

interface WrapPropWriteInterface
{
    public string $note { set; }
}

interface WrapPropBothInterface
{
    public string $title { get; set; }
}

class WrapPropAccessConcrete extends WrapSigBaseConcrete implements
    WrapPropReadInterface,
    WrapPropWriteInterface,
    WrapPropBothInterface
{
    public string $label = 'read';

    public string $note = 'start';

    public string $title = 'both';
}

it('keeps another interface that declares a property', function (): void {
    $target = new WrapPropAccessConcrete();
    $wrapper = wrapSigWrapper($target, $this->createStub(ContainerInterface::class));

    /** @var WrapPropReadInterface&WrapPropWriteInterface&WrapPropBothInterface $wrapper */
    $wrapper->note = 'written';
    $wrapper->title = 'retitled';

    expect($wrapper)
        ->toBeInstanceOf(WrapPropReadInterface::class)
        ->toBeInstanceOf(WrapPropWriteInterface::class)
        ->toBeInstanceOf(WrapPropBothInterface::class)
        ->and($wrapper->label)->toBe('read')
        ->and($wrapper->title)->toBe('retitled')
        ->and($target->note)->toBe('written')
        ->and($target->title)->toBe('retitled');
});

interface WrapPropNamedInterface
{
    public string $name { get; }
}

interface WrapPropChildInterface extends WrapPropNamedInterface
{
    public function describe(): string;
}

class WrapPropChildConcrete extends WrapSigBaseConcrete implements WrapPropChildInterface
{
    public string $name = 'child';

    public function describe(): string
    {
        return $this->name;
    }
}

class WrapLeftOutMixedConcrete extends WrapSigBaseConcrete implements WrapOtherInterface, WrapSigStaticMethodInterface
{
    public static function make(): string
    {
        return 'made';
    }

    public function other(
        string $value,
    ): string {
        return 'other:' . $value;
    }

    public function notify(
        string ...$tags,
    ): void {}
}

it('still keeps the other interfaces of the same class that it can reproduce', function (): void {
    $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
        WrapPluggedInterface::class,
        new PluginRegistry(),
        WrapLeftOutMixedConcrete::class,
    );

    expect(array_values(new ReflectionClass($className)->getInterfaceNames()))
        ->toBe([WrapPluggedInterface::class, WrapOtherInterface::class, PluginInterceptedInterface::class]);
});

it('keeps another interface that inherits a property from a parent interface', function (): void {
    $wrapper = wrapSigWrapper(new WrapPropChildConcrete(), $this->createStub(ContainerInterface::class));

    /** @var WrapPropChildInterface $wrapper */
    expect($wrapper)
        ->toBeInstanceOf(WrapPropChildInterface::class)
        ->toBeInstanceOf(WrapPropNamedInterface::class)
        ->and($wrapper->name)->toBe('child')
        ->and($wrapper->describe())->toBe('child');
});

interface WrapPropPluggedInterface
{
    public string $name { get; }

    public function plugged(
        string $value,
    ): string;
}

class WrapPropSharedConcrete implements WrapPropPluggedInterface, WrapPropNamedInterface
{
    public string $name = 'shared';

    public function plugged(
        string $value,
    ): string {
        return $value;
    }
}

it(
    'declares a property once when the plugged interface and another interface declare it the same way',
    function (): void {
        $generator = new InterceptorClassGenerator();
        $code = $generator->generateInterfaceWrapperCode(
            WrapPropPluggedInterface::class,
            new PluginRegistry(),
            WrapPropSharedConcrete::class,
        );
        $className = $generator->generateInterfaceWrapper(
            WrapPropPluggedInterface::class,
            new PluginRegistry(),
            WrapPropSharedConcrete::class,
        );
        $wrapper = wrapInstance(
            $className,
            new WrapPropSharedConcrete(),
            new PluginRegistry(),
            $this->createStub(ContainerInterface::class),
        );

        /** @var WrapPropNamedInterface $wrapper */
        expect(substr_count($code, 'string $name {'))->toBe(1)
            ->and($wrapper)->toBeInstanceOf(WrapPropNamedInterface::class)
            ->and($wrapper->name)->toBe('shared');
    },
);

interface WrapPropWideInterface
{
    public string|int $name { get; }
}

interface WrapPropSettableInterface
{
    public string $name { get; set; }
}

class WrapPropWideConcrete implements WrapPropPluggedInterface, WrapPropWideInterface
{
    public string $name = 'wide';

    public function plugged(
        string $value,
    ): string {
        return $value;
    }
}

class WrapPropSettableConcrete implements WrapPropPluggedInterface, WrapPropSettableInterface
{
    public string $name = 'settable';

    public function plugged(
        string $value,
    ): string {
        return $value;
    }
}

interface WrapPropFirstInterface
{
    public string $tag { get; }
}

interface WrapPropSecondInterface
{
    public string|int $tag { get; }
}

class WrapPropClashingConcrete extends WrapSigBaseConcrete implements WrapPropFirstInterface, WrapPropSecondInterface
{
    public string $tag = 'tag';
}

interface WrapPropGetParentInterface
{
    public string $mix { get; }
}

interface WrapPropSetParentInterface
{
    public string $mix { set; }
}

interface WrapPropMergedInterface extends WrapPropGetParentInterface, WrapPropSetParentInterface {}

class WrapPropMergedConcrete extends WrapSigBaseConcrete implements WrapPropMergedInterface
{
    public string $mix = 'mix';
}

it(
    'leaves out another interface whose property clashes',
    function (string $plugged, string $concrete, array $kept): void {
        $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
            $plugged,
            new PluginRegistry(),
            $concrete,
        );

        expect(array_values(new ReflectionClass($className)->getInterfaceNames()))
            ->toBe([$plugged, ...$kept, PluginInterceptedInterface::class]);
    },
)->with([
    'other type' => [WrapPropPluggedInterface::class, WrapPropWideConcrete::class, []],
    'other hooks' => [WrapPropPluggedInterface::class, WrapPropSettableConcrete::class, []],
    'interface kept before it' => [
        WrapPluggedInterface::class,
        WrapPropClashingConcrete::class,
        [WrapPropFirstInterface::class],
    ],
    'parents with different hooks' => [
        WrapPluggedInterface::class,
        WrapPropMergedConcrete::class,
        [WrapPropGetParentInterface::class],
    ],
]);

interface WrapOrderFlagMethodInterface
{
    public string $flag { get; }

    public function shared(
        string $value,
    ): string;
}

interface WrapOrderPlainMethodInterface
{
    public function shared(
        int $value,
    ): string;
}

class WrapOrderMethodConcrete extends WrapSigBaseConcrete implements
    WrapOrderFlagMethodInterface,
    WrapOrderPlainMethodInterface
{
    public string $flag = 'flag';

    public function shared(
        int|string $value,
    ): string {
        return 'shared:' . $value;
    }
}

interface WrapOrderFlagConstantInterface
{
    public const string LABEL = 'label';

    public string $flag { get; }
}

interface WrapOrderPlainConstantInterface
{
    public const string LABEL = 'label';
}

class WrapOrderConstantConcrete extends WrapSigBaseConcrete implements
    WrapOrderFlagConstantInterface,
    WrapOrderPlainConstantInterface
{
    public const string LABEL = 'label';

    public string $flag = 'flag';
}

it(
    'still keeps an interface without properties when one with a property clashes with it',
    function (string $concrete, string $kept): void {
        $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
            WrapPluggedInterface::class,
            new PluginRegistry(),
            $concrete,
        );

        expect(array_values(new ReflectionClass($className)->getInterfaceNames()))
            ->toBe([WrapPluggedInterface::class, $kept, PluginInterceptedInterface::class]);
    },
)->with([
    'same method' => [WrapOrderMethodConcrete::class, WrapOrderPlainMethodInterface::class],
    'same constant' => [WrapOrderConstantConcrete::class, WrapOrderPlainConstantInterface::class],
]);

interface WrapCaseUpperInterface
{
    public function getID(): int;
}

interface WrapCaseLowerInterface
{
    public string $caption { get; }

    public function getId(): int;
}

class WrapCaseConcrete extends WrapSigBaseConcrete implements WrapCaseUpperInterface, WrapCaseLowerInterface
{
    public string $caption = 'case';

    public function getId(): int
    {
        return 7;
    }
}

it('keeps two interfaces whose method names differ only in case', function (): void {
    $wrapper = wrapSigWrapper(new WrapCaseConcrete(), $this->createStub(ContainerInterface::class));

    /** @var WrapCaseUpperInterface&WrapCaseLowerInterface $wrapper */
    expect($wrapper)
        ->toBeInstanceOf(WrapCaseUpperInterface::class)
        ->toBeInstanceOf(WrapCaseLowerInterface::class)
        ->and($wrapper->getID())->toBe(7)
        ->and($wrapper->caption)->toBe('case');
});

interface WrapNarrowBaseInterface
{
    public string|int $value { get; }
}

interface WrapNarrowPluggedInterface extends WrapNarrowBaseInterface
{
    public string $value { get; }

    public function plugged(
        string $value,
    ): string;
}

interface WrapNarrowOtherInterface extends WrapNarrowBaseInterface
{
    public function extra(): string;
}

class WrapNarrowConcrete implements WrapNarrowPluggedInterface, WrapNarrowOtherInterface
{
    public string $value = 'narrow';

    public function plugged(
        string $value,
    ): string {
        return $value;
    }

    public function extra(): string
    {
        return 'extra';
    }
}

it(
    'keeps another interface that inherits a property the plugged interface declares again with a narrower type',
    function (): void {
        $generator = new InterceptorClassGenerator();
        $className = $generator->generateInterfaceWrapper(
            WrapNarrowPluggedInterface::class,
            new PluginRegistry(),
            WrapNarrowConcrete::class,
        );
        $wrapper = wrapInstance(
            $className,
            new WrapNarrowConcrete(),
            new PluginRegistry(),
            $this->createStub(ContainerInterface::class),
        );

        /** @var WrapNarrowOtherInterface $wrapper */
        expect($wrapper)->toBeInstanceOf(WrapNarrowOtherInterface::class)
            ->and($wrapper->value)->toBe('narrow')
            ->and($wrapper->extra())->toBe('extra');
    },
);

interface WrapSelfPropInterface
{
    public ?self $parent { get; }
}

class WrapSelfPropConcrete extends WrapSigBaseConcrete implements WrapSelfPropInterface
{
    public function __construct(
        public ?WrapSelfPropInterface $parent = null,
    ) {}
}

it('keeps another interface with a property typed self', function (): void {
    $parent = new WrapSelfPropConcrete();
    $wrapper = wrapSigWrapper(new WrapSelfPropConcrete($parent), $this->createStub(ContainerInterface::class));

    /** @var WrapSelfPropInterface $wrapper */
    expect($wrapper)->toBeInstanceOf(WrapSelfPropInterface::class)
        ->and($wrapper->parent)->toBe($parent);
});

interface WrapReservedPropInterface
{
    public string $pluginTarget { get; }
}

class WrapReservedPropConcrete extends WrapSigBaseConcrete implements WrapReservedPropInterface
{
    public string $pluginTarget = 'mine';
}

it('keeps another interface whose property has a name the interceptor uses itself', function (): void {
    $target = new WrapReservedPropConcrete();
    $wrapper = wrapSigWrapper($target, $this->createStub(ContainerInterface::class));

    /** @var WrapReservedPropInterface&PluginInterceptedInterface $wrapper */
    expect($wrapper)->toBeInstanceOf(WrapReservedPropInterface::class)
        ->and($wrapper->pluginTarget)->toBe('mine')
        ->and($wrapper->getPluginTarget())->toBe($target);
});

interface WrapPropOwnPluginInterface
{
    public string $own { get; }

    public function ping(): string;
}

class WrapPropOwnPluginConcrete extends WrapSigBaseConcrete implements WrapPropOwnPluginInterface
{
    public string $own = 'own';

    public function ping(): string
    {
        return 'pong';
    }
}

it('still leaves out another interface with a property when it has plugins of its own', function (): void {
    $registry = wrapRegistryShortCircuiting(WrapPropOwnPluginInterface::class, 'ping');

    $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
        WrapPluggedInterface::class,
        $registry,
        WrapPropOwnPluginConcrete::class,
    );

    expect(array_values(new ReflectionClass($className)->getInterfaceNames()))
        ->toBe([WrapPluggedInterface::class, PluginInterceptedInterface::class]);
});

interface WrapAlphaPropInterface
{
    public string $alpha { get; }
}

class WrapAlphaPropConcrete extends WrapConcrete implements WrapAlphaPropInterface
{
    public string $alpha = 'alpha';
}

it('lists the kept interfaces by name, whether or not they declare a property', function (): void {
    $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
        WrapPluggedInterface::class,
        new PluginRegistry(),
        WrapAlphaPropConcrete::class,
    );

    expect(array_values(new ReflectionClass($className)->getInterfaceNames()))->toBe([
        WrapPluggedInterface::class,
        WrapAlphaPropInterface::class,
        WrapOtherInterface::class,
        PluginInterceptedInterface::class,
    ]);
});

// ---------------------------------------------------------------------------
// Several plugged targets
// ---------------------------------------------------------------------------

class MultiTargetPlugin {}

class MultiTargetSecondPlugin {}

/**
 * A registry with one before hook per target, each with its own plugin class.
 *
 * @param array<class-string, string> $hooks Target => hooked method
 */
function multiTargetRegistry(
    array $hooks,
): PluginRegistry {
    $registry = new PluginRegistry();
    $pluginClasses = [MultiTargetPlugin::class, MultiTargetSecondPlugin::class];

    foreach (array_keys($hooks) as $index => $targetClass) {
        $registry->register(new PluginDefinition(
            pluginClass: $pluginClasses[$index],
            targetClass: $targetClass,
            beforeMethods: [$hooks[$targetClass] => ['pluginMethod' => 'before']],
        ));
    }

    return $registry;
}

interface MultiMainInterface
{
    public function main(): string;
}

interface MultiSecondInterface
{
    public function second(): string;
}

class MultiBothConcrete implements MultiMainInterface, MultiSecondInterface
{
    public function main(): string
    {
        return 'main';
    }

    public function second(): string
    {
        return 'second';
    }
}

it('generates a wrapper that implements and intercepts every plugged interface it is given', function (): void {
    $registry = multiTargetRegistry([
        MultiMainInterface::class => 'main',
        MultiSecondInterface::class => 'second',
    ]);
    $targets = [MultiMainInterface::class, MultiSecondInterface::class];
    $generator = new InterceptorClassGenerator();

    $code = $generator->generateInterfaceWrapperCode(
        MultiMainInterface::class,
        $registry,
        MultiBothConcrete::class,
        $targets,
    );
    $className = $generator->generateInterfaceWrapper(
        MultiMainInterface::class,
        $registry,
        MultiBothConcrete::class,
        $targets,
    );

    expect(class_implements($className))->toHaveKey(MultiSecondInterface::class)
        ->and($code)->toContain("interceptCall('main'")
        ->toContain("interceptCall('second'");
});

interface MultiAlphaSharedInterface
{
    public function total(): int;
}

interface MultiPluggedSharedInterface
{
    public function total(): int;
}

interface MultiSharedMainInterface
{
    public function main(): string;
}

class MultiSharedConcrete implements MultiSharedMainInterface, MultiAlphaSharedInterface, MultiPluggedSharedInterface
{
    public function main(): string
    {
        return 'main';
    }

    public function total(): int
    {
        return 1;
    }
}

it('intercepts a method that a kept interface without plugins shares with a plugged one', function (): void {
    // The registry spells nothing differently here: MultiAlphaSharedInterface has no plugins and sorts first
    $registry = multiTargetRegistry([
        MultiSharedMainInterface::class => 'main',
        MultiPluggedSharedInterface::class => 'total',
    ]);

    $code = new InterceptorClassGenerator()->generateInterfaceWrapperCode(
        MultiSharedMainInterface::class,
        $registry,
        MultiSharedConcrete::class,
        [MultiSharedMainInterface::class, MultiPluggedSharedInterface::class],
    );

    expect($code)->toContain("interceptCall('total'")
        ->not->toContain('getPluginTarget()->total(');
});

interface MultiNamedMainInterface
{
    public function main(): string;
}

interface MultiNamedOtherInterface
{
    public function first(): string;

    public function second(): string;
}

class MultiNamedConcrete implements MultiNamedMainInterface, MultiNamedOtherInterface
{
    public function main(): string
    {
        return 'main';
    }

    public function first(): string
    {
        return 'first';
    }

    public function second(): string
    {
        return 'second';
    }
}

it('gives wrappers that intercept different methods different names', function (): void {
    $targets = [MultiNamedMainInterface::class, MultiNamedOtherInterface::class];
    $first = multiTargetRegistry([
        MultiNamedMainInterface::class => 'main',
        MultiNamedOtherInterface::class => 'first',
    ]);
    $second = multiTargetRegistry([
        MultiNamedMainInterface::class => 'main',
        MultiNamedOtherInterface::class => 'second',
    ]);
    $generator = new InterceptorClassGenerator();
    $wrapper = fn (InterceptorClassGenerator $generator, PluginRegistry $registry, array $targets): string =>
        $generator->generateInterfaceWrapper(
            MultiNamedMainInterface::class,
            $registry,
            MultiNamedConcrete::class,
            $targets,
        );

    $firstClass = $wrapper($generator, $first, $targets);
    // The same generator has the first class in its cache, a new one finds it declared
    $secondClass = $wrapper($generator, $second, $targets);
    $fromNewGenerator = $wrapper(new InterceptorClassGenerator(), $second, $targets);
    // With one target, the other interface is plugged and no target: it is left out
    $oneTarget = $wrapper($generator, $first, [MultiNamedMainInterface::class]);

    expect($secondClass)->not->toBe($firstClass)
        ->and($fromNewGenerator)->toBe($secondClass)
        ->and($oneTarget)->not->toBe($firstClass);
});

interface MultiNeverMainInterface
{
    public function main(): string;
}

interface MultiNeverInterface
{
    public function abort(): never;
}

class MultiNeverConcrete implements MultiNeverMainInterface, MultiNeverInterface
{
    public function main(): string
    {
        return 'main';
    }

    public function abort(): never
    {
        throw new RuntimeException('aborted');
    }
}

it('generates a wrapper for a hooked method of a kept interface that returns never', function (): void {
    $registry = multiTargetRegistry([
        MultiNeverMainInterface::class => 'main',
        MultiNeverInterface::class => 'abort',
    ]);
    $targets = [MultiNeverMainInterface::class, MultiNeverInterface::class];
    $generator = new InterceptorClassGenerator();

    // Checked before the class is loaded: a `return` in a never method is a fatal error that no test catches
    expect($generator->generateInterfaceWrapperCode(
        MultiNeverMainInterface::class,
        $registry,
        MultiNeverConcrete::class,
        $targets,
    ))->not->toContain("return \$this->interceptCall('abort'");

    $className = $generator->generateInterfaceWrapper(
        MultiNeverMainInterface::class,
        $registry,
        MultiNeverConcrete::class,
        $targets,
    );

    expect(class_implements($className))->toHaveKey(MultiNeverInterface::class);
});

interface MultiSubclassInterface
{
    public function load(): string;
}

class MultiSubclassTarget implements MultiSubclassInterface
{
    // PHP compares method names without case: this is the method of the interface
    public function Load(): string
    {
        return 'loaded';
    }

    public function save(): string
    {
        return 'saved';
    }

    public function other(): string
    {
        return 'other';
    }
}

interface MultiCopyMainInterface
{
    public function with(): static;

    public function main(): string;
}

interface MultiCopySecondInterface
{
    public function second(): string;
}

class MultiCopyConcrete implements MultiCopyMainInterface, MultiCopySecondInterface
{
    public function with(): static
    {
        return clone $this;
    }

    public function main(): string
    {
        return 'main';
    }

    public function second(): string
    {
        return 'second';
    }
}

class MultiCopyMainPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function main(
        string $result,
    ): string {
        return $result . '+first';
    }
}

class MultiCopySecondPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function second(
        string $result,
    ): string {
        return $result . '+second';
    }
}

it('keeps all targets on a copy that a static-returning method returns', function (): void {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: MultiCopyMainPlugin::class,
        targetClass: MultiCopyMainInterface::class,
        afterMethods: ['main' => ['pluginMethod' => 'main']],
    ));
    $registry->register(new PluginDefinition(
        pluginClass: MultiCopySecondPlugin::class,
        targetClass: MultiCopySecondInterface::class,
        afterMethods: ['second' => ['pluginMethod' => 'second']],
    ));
    $targets = [MultiCopyMainInterface::class, MultiCopySecondInterface::class];
    $className = new InterceptorClassGenerator()->generateInterfaceWrapper(
        MultiCopyMainInterface::class,
        $registry,
        MultiCopyConcrete::class,
        $targets,
    );
    $wrapper = new $className();
    $wrapper->initInterception(new MultiCopyConcrete(), $targets, new Container(), $registry);

    $copy = $wrapper->with();

    expect($copy)->not->toBe($wrapper)
        ->toBeInstanceOf($className)
        ->and($copy->main())->toBe('main+first')
        ->and($copy->second())->toBe('second+second');
});

class MultiSubclassFinalTarget implements MultiSubclassInterface
{
    final public function Load(): string
    {
        return 'loaded';
    }
}

it('overrides the methods that any of the targets hooks in a subclass', function (): void {
    $registry = multiTargetRegistry([
        MultiSubclassInterface::class => 'load',
        MultiSubclassTarget::class => 'save',
    ]);
    $targets = [MultiSubclassInterface::class, MultiSubclassTarget::class];
    $generator = new InterceptorClassGenerator();

    $className = $generator->generateConcreteSubclass(MultiSubclassTarget::class, $registry, $targets);
    $overridden = array_map(
        fn (ReflectionMethod $method): string => $method->getName(),
        array_filter(
            new ReflectionClass($className)->getMethods(),
            fn (ReflectionMethod $method): bool => $method->getDeclaringClass()->getName() === $className
                && in_array($method->getName(), ['Load', 'save', 'other'], true),
        ),
    );

    expect(array_values($overridden))->toEqualCanonicalizing(['Load', 'save'])
        ->and($generator->canExtend(MultiSubclassTarget::class, $targets, $registry))->toBeTrue();

    // A final method that only the interface hooks, spelled in another case
    $finalRegistry = multiTargetRegistry([MultiSubclassInterface::class => 'load']);

    expect($generator->canExtend(
        MultiSubclassFinalTarget::class,
        [MultiSubclassInterface::class, MultiSubclassFinalTarget::class],
        $finalRegistry,
    ))->toBeFalse()
        ->and($generator->canExtend(
            MultiSubclassFinalTarget::class,
            [MultiSubclassFinalTarget::class],
            $finalRegistry,
        ))->toBeTrue();
});
