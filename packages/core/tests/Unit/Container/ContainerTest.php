<?php

declare(strict_types=1);

use Acme\Missing\Widget;
use Marko\Core\Container\Container;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;
use Marko\NotInstalledPackage\Contracts\WidgetInterface;
use Marko\TestFixture\Exceptions\NoDriverException;
use Marko\TestFixture\SomeInterface;
use Marko\TestFixtureAware\Exceptions\NoDriverException as AwareNoDriverException;
use Marko\TestFixtureAware\SomeInterface as AwareSomeInterface;
use Marko\TestFixtureNoDriver\SomeInterface as NoDriverSomeInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface as PsrContainerInterface;

require_once __DIR__ . '/Fixtures/TestFixtureInterface.php';
require_once __DIR__ . '/Fixtures/TestFixtureNoDriverException.php';
require_once __DIR__ . '/Fixtures/TestFixtureNoDriverInterface.php';
require_once __DIR__ . '/Fixtures/TestFixtureAwareInterface.php';
require_once __DIR__ . '/Fixtures/TestFixtureAwareNoDriverException.php';

// Test fixtures - classes used for testing
class SimpleClass {}

class DependencyClass {}

class CallableParentJob
{
    public function handle(
        string $name,
    ): string {
        return $name;
    }
}

class CallableChildJob extends CallableParentJob {}

readonly class ClassWithDependency
{
    public function __construct(
        public DependencyClass $dependency,
    ) {}
}

class DeepDependency {}

enum EnumParameterMode
{
    case Fast;
    case Slow;
}

readonly class NeedsRequiredEnum
{
    public function __construct(
        public EnumParameterMode $mode,
    ) {}
}

readonly class NeedsEnumWithDefault
{
    public function __construct(
        public EnumParameterMode $mode = EnumParameterMode::Fast,
    ) {}
}

readonly class ClassNeedingUninstalledMarkoPackage
{
    public function __construct(
        public WidgetInterface $widget,
    ) {}
}

readonly class ClassNeedingMissingVendorClass
{
    public function __construct(
        public Widget $widget,
    ) {}
}

readonly class MiddleDependency
{
    public function __construct(
        public DeepDependency $deep,
    ) {}
}

readonly class ClassWithNestedDependencies
{
    public function __construct(
        public MiddleDependency $middle,
        public SimpleClass $simple,
    ) {}
}

interface UnboundInterface {}

interface HasPreferenceInterface {}

interface HasPreferenceBoundInterface {}

interface HasPreferenceDeadEndInterface {}

class HasPreferenceFirst implements HasPreferenceInterface, HasPreferenceBoundInterface {}

class HasPreferenceSecond extends HasPreferenceFirst {}

readonly class ClassWithInterfaceDependency
{
    public function __construct(
        public UnboundInterface $dependency,
    ) {}
}

readonly class ClassWithDefaultScalarValue
{
    public function __construct(
        public string $name = 'default',
        public ?int $count = null,
    ) {}
}

readonly class ClassWithMixedDependencies
{
    public function __construct(
        public SimpleClass $simple,
        public string $name = 'default',
    ) {}
}

readonly class ClassWithClosureParameter
{
    public function __construct(
        public SimpleClass $simple,
        public ?Closure $factory = null,
    ) {}
}

// Circular dependency fixtures
class CircularA
{
    public function __construct(CircularB $b) {}
}

class CircularB
{
    public function __construct(CircularA $a) {}
}

class SelfReferencing
{
    public function __construct(SelfReferencing $self) {}
}

it('throws CircularDependencyException when two classes have mutual constructor dependencies', function (): void {
    $container = new Container();

    expect(fn () => $container->get(CircularA::class))
        ->toThrow(CircularDependencyException::class);
});

it('throws CircularDependencyException for a self-referencing constructor dependency', function (): void {
    $container = new Container();

    expect(fn () => $container->get(SelfReferencing::class))
        ->toThrow(CircularDependencyException::class);
});

it('implements Psr ContainerExceptionInterface on CircularDependencyException', function (): void {
    $container = new Container();
    $exception = null;

    try {
        $container->get(CircularA::class);
    } catch (CircularDependencyException $e) {
        $exception = $e;
    }

    expect($exception)
        ->toBeInstanceOf(CircularDependencyException::class)
        ->toBeInstanceOf(ContainerExceptionInterface::class);
});

it('can resolve a class again after a previous resolution threw an exception', function (): void {
    $container = new Container();

    // First attempt - circular dependency throws
    try {
        $container->get(CircularA::class);
    } catch (CircularDependencyException) {
        // expected
    }

    // Second attempt - should throw CircularDependencyException again (not be stuck)
    expect(fn () => $container->get(CircularA::class))
        ->toThrow(CircularDependencyException::class);
});

it('still resolves a normal acyclic dependency graph', function (): void {
    $container = new Container();

    $instance = $container->get(ClassWithNestedDependencies::class);

    expect($instance)->toBeInstanceOf(ClassWithNestedDependencies::class)
        ->and($instance->middle)->toBeInstanceOf(MiddleDependency::class)
        ->and($instance->middle->deep)->toBeInstanceOf(DeepDependency::class);
});

it('includes the dependency chain in the CircularDependencyException message', function (): void {
    $container = new Container();
    $exception = null;

    try {
        $container->get(CircularA::class);
    } catch (CircularDependencyException $e) {
        $exception = $e;
    }

    expect($exception)
        ->not->toBeNull()
        ->and($exception->getMessage())
        ->toContain(CircularA::class)
        ->toContain(CircularB::class);
});

it('resolves a class with no constructor dependencies', function (): void {
    $container = new Container();

    $instance = $container->get(SimpleClass::class);

    expect($instance)->toBeInstanceOf(SimpleClass::class);
});

it('resolves a class with concrete class dependencies via autowiring', function (): void {
    $container = new Container();

    $instance = $container->get(ClassWithDependency::class);

    expect($instance)
        ->toBeInstanceOf(ClassWithDependency::class)
        ->and($instance->dependency)
        ->toBeInstanceOf(DependencyClass::class);
});

it('resolves nested dependencies recursively', function (): void {
    $container = new Container();

    $instance = $container->get(ClassWithNestedDependencies::class);

    expect($instance)
        ->toBeInstanceOf(ClassWithNestedDependencies::class)
        ->and($instance->middle)
        ->toBeInstanceOf(MiddleDependency::class)
        ->and($instance->middle->deep)
        ->toBeInstanceOf(DeepDependency::class)
        ->and($instance->simple)
        ->toBeInstanceOf(SimpleClass::class);
});

it('throws BindingException when dependency cannot be resolved', function (): void {
    $container = new Container();

    expect(fn () => $container->get(ClassWithInterfaceDependency::class))
        ->toThrow(BindingException::class);
});

it(
    'throws BindingException naming the Marko package to install when a dependency type does not exist',
    function (): void {
        $container = new Container();

        try {
            $container->get(ClassNeedingUninstalledMarkoPackage::class);
            $this->fail('Expected BindingException');
        } catch (BindingException $e) {
            expect($e->getMessage())->toContain('Marko\\NotInstalledPackage\\Contracts\\WidgetInterface')
                ->and($e->getContext())->toContain(ClassNeedingUninstalledMarkoPackage::class)
                ->and($e->getSuggestion())->toContain('composer require marko/not-installed-package');
        }
    },
);

it(
    'throws BindingException instead of ReflectionException for a non-Marko type that does not exist',
    function (): void {
        $container = new Container();

        try {
            $container->get(ClassNeedingMissingVendorClass::class);
            $this->fail('Expected BindingException');
        } catch (BindingException $e) {
            expect($e->getMessage())->toContain('Acme\\Missing\\Widget')
                ->and($e->getSuggestion())->not->toContain('composer require marko/');
        }
    },
);

it('throws BindingException when getting a class that does not exist directly', function (): void {
    $container = new Container();

    expect(fn () => $container->get('Marko\\NotInstalledPackage\\Widget'))
        ->toThrow(BindingException::class, "Cannot resolve 'Marko\\NotInstalledPackage\\Widget'");
});

it('returns same instance for shared bindings (singleton behavior)', function (): void {
    $container = new Container();
    $container->singleton(SimpleClass::class);

    $instance1 = $container->get(SimpleClass::class);
    $instance2 = $container->get(SimpleClass::class);

    expect($instance1)->toBe($instance2);
});

it('creates new instance for non-shared bindings', function (): void {
    $container = new Container();

    $instance1 = $container->get(SimpleClass::class);
    $instance2 = $container->get(SimpleClass::class);

    expect($instance1)->not->toBe($instance2);
});

it('implements PSR-11 ContainerInterface', function (): void {
    $container = new Container();

    expect($container)->toBeInstanceOf(PsrContainerInterface::class);
});

it('returns true from has() for resolvable classes', function (): void {
    $container = new Container();

    expect($container->has(SimpleClass::class))->toBeTrue()
        ->and($container->has(ClassWithDependency::class))->toBeTrue()
        ->and($container->has(ClassWithNestedDependencies::class))->toBeTrue();
});

it('returns false from has() for non-resolvable interfaces without binding', function (): void {
    $container = new Container();

    expect($container->has(UnboundInterface::class))->toBeFalse()
        ->and($container->has('NonExistentClass'))->toBeFalse();
});

it('reports instances registered via instance() from has()', function (): void {
    $container = new Container();
    $container->instance(UnboundInterface::class, new class () implements UnboundInterface {});

    expect($container->has(UnboundInterface::class))->toBeTrue();
});

it('returns true from has() for an interface that only a Preference provides', function (): void {
    $registry = new PreferenceRegistry();
    $registry->register(HasPreferenceInterface::class, HasPreferenceFirst::class);
    $container = new Container($registry);

    expect($container->get(HasPreferenceInterface::class))->toBeInstanceOf(HasPreferenceFirst::class)
        ->and($container->has(HasPreferenceInterface::class))->toBeTrue();
});

it('follows a Preference chain in has()', function (): void {
    $registry = new PreferenceRegistry();
    $registry->register(HasPreferenceInterface::class, HasPreferenceFirst::class);
    $registry->register(HasPreferenceFirst::class, HasPreferenceSecond::class);
    $container = new Container($registry);

    expect($container->has(HasPreferenceInterface::class))->toBeTrue();
});

it('returns true from has() when a Preference leads to a bound interface', function (): void {
    $registry = new PreferenceRegistry();
    $registry->register(HasPreferenceInterface::class, HasPreferenceBoundInterface::class);
    $container = new Container($registry);
    $container->bind(HasPreferenceBoundInterface::class, HasPreferenceFirst::class);

    expect($container->has(HasPreferenceInterface::class))->toBeTrue();
});

it(
    'returns false from has() when a Preference leads to an interface nothing provides',
    function (): void {
        $registry = new PreferenceRegistry();
        $registry->register(HasPreferenceInterface::class, HasPreferenceDeadEndInterface::class);
        $container = new Container($registry);
        $container->bind(HasPreferenceInterface::class, HasPreferenceFirst::class);

        expect($container->has(HasPreferenceInterface::class))->toBeFalse()
            ->and(fn () => $container->get(HasPreferenceInterface::class))->toThrow(BindingException::class);
    },
);

it('passes the Preference of an interface to a nullable parameter of call()', function (): void {
    $registry = new PreferenceRegistry();
    $registry->register(HasPreferenceInterface::class, HasPreferenceFirst::class);
    $container = new Container($registry);

    $result = $container->call(fn (?HasPreferenceInterface $dependency) => $dependency);

    expect($result)->toBeInstanceOf(HasPreferenceFirst::class);
});

it('returns true from has() for a registered instance whatever its Preference is', function (): void {
    $registry = new PreferenceRegistry();
    $registry->register(HasPreferenceInterface::class, HasPreferenceDeadEndInterface::class);
    $container = new Container($registry);
    $container->instance(HasPreferenceInterface::class, new HasPreferenceFirst());

    expect($container->has(HasPreferenceInterface::class))->toBeTrue();
});

it('resolves closure bindings by calling the closure with container', function (): void {
    $container = new Container();
    $container->bind(UnboundInterface::class, fn (Container $c) => new class () implements UnboundInterface {});

    $instance = $container->get(UnboundInterface::class);

    expect($instance)->toBeInstanceOf(UnboundInterface::class);
});

it('passes container to closure bindings for dependency resolution', function (): void {
    $container = new Container();
    $container->bind(UnboundInterface::class, function (Container $c) {
        $dependency = $c->get(DependencyClass::class);

        return new readonly class ($dependency) implements UnboundInterface
        {
            public function __construct(public DependencyClass $dep) {}
        };
    });

    $instance = $container->get(UnboundInterface::class);

    expect($instance)->toBeInstanceOf(UnboundInterface::class)
        ->and($instance->dep)->toBeInstanceOf(DependencyClass::class);
});

it('caches closure binding result when marked as singleton', function (): void {
    $container = new Container();
    $container->singleton(UnboundInterface::class);
    $container->bind(UnboundInterface::class, fn (Container $c) => new class () implements UnboundInterface {});

    $instance1 = $container->get(UnboundInterface::class);
    $instance2 = $container->get(UnboundInterface::class);

    expect($instance1)->toBe($instance2);
});

it('uses default values for scalar parameters', function (): void {
    $container = new Container();

    $instance = $container->get(ClassWithDefaultScalarValue::class);

    expect($instance)->toBeInstanceOf(ClassWithDefaultScalarValue::class)
        ->and($instance->name)->toBe('default')
        ->and($instance->count)->toBeNull();
});

it('resolves class dependencies while using default scalar values', function (): void {
    $container = new Container();

    $instance = $container->get(ClassWithMixedDependencies::class);

    expect($instance)->toBeInstanceOf(ClassWithMixedDependencies::class)
        ->and($instance->simple)->toBeInstanceOf(SimpleClass::class)
        ->and($instance->name)->toBe('default');
});

it('calls a closure with no parameters', function (): void {
    $container = new Container();

    $result = $container->call(fn () => 'hello');

    expect($result)->toBe('hello');
});

it('resolves nullable typed parameters to null when not bound in container', function (): void {
    $container = new Container();

    $result = $container->call(fn (?UnboundInterface $dep) => $dep);

    expect($result)->toBeNull();
});

it('returns the callable return value', function (): void {
    $container = new Container();

    $result = $container->call(fn () => 42);

    expect($result)->toBe(42);
});

it('throws BindingException for unresolvable callable parameters', function (): void {
    $container = new Container();

    expect(fn () => $container->call(fn (string $name) => $name))
        ->toThrow(BindingException::class, "Cannot resolve parameter '\$name' in callable");
});

it('uses default values for scalar parameters in callables', function (): void {
    $container = new Container();

    $result = $container->call(fn (string $name = 'world') => "hello $name");

    expect($result)->toBe('hello world');
});

it('resolves multiple parameters from the container', function (): void {
    $container = new Container();

    $result = $container->call(fn (SimpleClass $simple, DependencyClass $dep) => [$simple, $dep]);

    expect($result[0])->toBeInstanceOf(SimpleClass::class)
        ->and($result[1])->toBeInstanceOf(DependencyClass::class);
});

it('resolves typed parameters from the container when calling a closure', function (): void {
    $container = new Container();

    $result = $container->call(fn (SimpleClass $simple) => $simple);

    expect($result)->toBeInstanceOf(SimpleClass::class);
});

it('passes an argument to the parameter with that name', function (): void {
    $container = new Container();

    $result = $container->call(fn (string $name) => $name, ['name' => 'Ada']);

    expect($result)->toBe('Ada');
});

it('resolves the parameters that were not passed', function (): void {
    $container = new Container();

    $result = $container->call(
        fn (string $name, SimpleClass $simple) => [$name, $simple],
        ['name' => 'Ada'],
    );

    expect($result[0])->toBe('Ada')
        ->and($result[1])->toBeInstanceOf(SimpleClass::class);
});

it('uses a passed argument instead of the instance the container holds', function (): void {
    $container = new Container();
    $container->instance(SimpleClass::class, new SimpleClass());
    $passed = new SimpleClass();

    $result = $container->call(fn (SimpleClass $simple) => $simple, ['simple' => $passed]);

    expect($result)->toBe($passed);
});

it('passes an explicit null to a class-typed parameter the container could resolve', function (): void {
    $container = new Container();

    $result = $container->call(fn (?SimpleClass $simple) => $simple, ['simple' => null]);

    expect($result)->toBeNull();
});

it('passes a closure argument as it is', function (): void {
    $container = new Container();
    $factory = fn (): int => 7;

    $result = $container->call(fn (Closure $factory) => $factory, ['factory' => $factory]);

    expect($result)->toBe($factory);
});

it(
    'throws for an argument that is not a parameter of the callable and lists the parameters without showing the value',
    function (): void {
        $container = new Container();
        $ran = false;

        try {
            $container->call(
                function (string $name, int $count = 1) use (&$ran): void {
                    $ran = true;
                },
                ['nme' => 'secret-value'],
            );
            $exception = null;
        } catch (BindingException $exception) {
        }

        expect($exception)->toBeInstanceOf(BindingException::class)
            ->and($ran)->toBeFalse()
            ->and($exception->getMessage())
            ->toContain("'nme'")
            ->toContain('{closure')
            ->and($exception->getSuggestion())
            ->toContain('name')
            ->toContain('count')
            ->and($exception->getMessage() . $exception->getContext() . $exception->getSuggestion())
            ->not->toContain('secret-value');
    },
);

it('names the class and method when a method parameter cannot be resolved', function (): void {
    $container = new Container();

    expect(fn () => $container->call(new CallableParentJob()->handle(...)))
        ->toThrow(
            BindingException::class,
            "Cannot resolve parameter '\$name' in callable '" . CallableParentJob::class . '::handle()\'',
        );
});

it('names the class of the object when the method is inherited', function (): void {
    $container = new Container();

    expect(fn () => $container->call(new CallableChildJob()->handle(...)))
        ->toThrow(
            BindingException::class,
            "in callable '" . CallableChildJob::class . '::handle()\'',
        );
});

it('uses default null for nullable Closure parameters', function (): void {
    $container = new Container();

    $instance = $container->get(ClassWithClosureParameter::class);

    expect($instance)->toBeInstanceOf(ClassWithClosureParameter::class)
        ->and($instance->simple)->toBeInstanceOf(SimpleClass::class)
        ->and($instance->factory)->toBeNull();
});

it('throws NoDriverException when interface package has one and no binding exists', function (): void {
    $container = new Container();

    expect(fn () => $container->get(SomeInterface::class))
        ->toThrow(NoDriverException::class);
});

it('still calls zero-argument noDriverInstalled factories', function (): void {
    $container = new Container();

    expect(fn () => $container->get(SomeInterface::class))
        ->toThrow(NoDriverException::class, 'No driver installed for TestFixture');
});

it('passes the requested interface to noDriverInstalled factories that accept a parameter', function (): void {
    $container = new Container();

    expect(fn () => $container->get(AwareSomeInterface::class))
        ->toThrow(AwareNoDriverException::class, 'Unresolved interface: ' . AwareSomeInterface::class);
});

it('throws generic BindingException when no NoDriverException class exists for the package', function (): void {
    $container = new Container();

    expect(fn () => $container->get(NoDriverSomeInterface::class))
        ->toThrow(BindingException::class);
});

it('falls back to BindingException for non-Marko interfaces', function (): void {
    $container = new Container();

    expect(fn () => $container->get(UnboundInterface::class))
        ->toThrow(BindingException::class);
});

it('does not check for NoDriverException on non-interface classes', function (): void {
    $container = new Container();

    expect(fn () => $container->get('NonExistentClass'))
        ->not->toThrow(NoDriverException::class);
});

it('accepts PluginInterceptor via setter method', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();
    $interceptor = new PluginInterceptor($container, $registry, new InterceptorClassGenerator());

    $container->setPluginInterceptor($interceptor);

    expect($container)->toBeInstanceOf(Container::class);
});

it('resolves classes without PluginInterceptor when none is set', function (): void {
    $container = new Container();

    $instance = $container->get(SimpleClass::class);

    expect($instance)->toBeInstanceOf(SimpleClass::class);
});

it('continues to work with PreferenceRegistry when PluginInterceptor is also set', function (): void {
    $preferenceRegistry = new PreferenceRegistry();
    $container = new Container($preferenceRegistry);
    $pluginRegistry = new PluginRegistry();
    $interceptor = new PluginInterceptor($container, $pluginRegistry, new InterceptorClassGenerator());

    $container->setPluginInterceptor($interceptor);

    $instance = $container->get(SimpleClass::class);

    expect($instance)->toBeInstanceOf(SimpleClass::class);
});

// Plugin interception test fixtures
class PluggableService
{
    public function getValue(): string
    {
        return 'original';
    }
}

class PluggableServicePlugin
{
    public function beforeGetValue(): ?array
    {
        return null;
    }
}

class PluginPreferredService extends PluggableService {}

describe('plugin interception', function (): void {
    it('wraps resolved instance with plugin proxy when plugins are registered', function (): void {
        $container = new Container();
        $registry = new PluginRegistry();
        $interceptor = new PluginInterceptor($container, $registry, new InterceptorClassGenerator());
        $container->setPluginInterceptor($interceptor);

        $registry->register(new PluginDefinition(
            pluginClass: PluggableServicePlugin::class,
            targetClass: PluggableService::class,
            beforeMethods: ['getValue' => ['pluginMethod' => 'beforeGetValue', 'sortOrder' => 10]],
        ));

        $instance = $container->get(PluggableService::class);

        expect($instance)->toBeInstanceOf(PluginInterceptedInterface::class);
    });

    it('returns raw instance when no plugins are registered for the class', function (): void {
        $container = new Container();
        $registry = new PluginRegistry();
        $interceptor = new PluginInterceptor($container, $registry, new InterceptorClassGenerator());
        $container->setPluginInterceptor($interceptor);

        $instance = $container->get(PluggableService::class);

        expect($instance)->toBeInstanceOf(PluggableService::class)
            ->and($instance)->not->toBeInstanceOf(PluginInterceptedInterface::class);
    });

    it('caches the proxy as the singleton instance on subsequent resolves', function (): void {
        $container = new Container();
        $registry = new PluginRegistry();
        $interceptor = new PluginInterceptor($container, $registry, new InterceptorClassGenerator());
        $container->setPluginInterceptor($interceptor);
        $container->singleton(PluggableService::class);

        $registry->register(new PluginDefinition(
            pluginClass: PluggableServicePlugin::class,
            targetClass: PluggableService::class,
            beforeMethods: ['getValue' => ['pluginMethod' => 'beforeGetValue', 'sortOrder' => 10]],
        ));

        $instance1 = $container->get(PluggableService::class);
        $instance2 = $container->get(PluggableService::class);

        expect($instance1)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and($instance1)->toBe($instance2);
    });

    it('wraps closure binding results with plugin proxy', function (): void {
        $container = new Container();
        $registry = new PluginRegistry();
        $interceptor = new PluginInterceptor($container, $registry, new InterceptorClassGenerator());
        $container->setPluginInterceptor($interceptor);

        $container->bind(PluggableService::class, fn () => new PluggableService());

        $registry->register(new PluginDefinition(
            pluginClass: PluggableServicePlugin::class,
            targetClass: PluggableService::class,
            beforeMethods: ['getValue' => ['pluginMethod' => 'beforeGetValue', 'sortOrder' => 10]],
        ));

        $instance = $container->get(PluggableService::class);

        expect($instance)->toBeInstanceOf(PluginInterceptedInterface::class);
    });

    it('does not wrap pre-registered instances from instance() method', function (): void {
        $container = new Container();
        $registry = new PluginRegistry();
        $interceptor = new PluginInterceptor($container, $registry, new InterceptorClassGenerator());
        $container->setPluginInterceptor($interceptor);

        $registry->register(new PluginDefinition(
            pluginClass: PluggableServicePlugin::class,
            targetClass: PluggableService::class,
            beforeMethods: ['getValue' => ['pluginMethod' => 'beforeGetValue', 'sortOrder' => 10]],
        ));

        $rawInstance = new PluggableService();
        $container->instance(PluggableService::class, $rawInstance);

        $resolved = $container->get(PluggableService::class);

        expect($resolved)->toBe($rawInstance)
            ->and($resolved)->not->toBeInstanceOf(PluginInterceptedInterface::class);
    });

    it('applies plugin proxy after preference resolution', function (): void {
        $preferenceRegistry = new PreferenceRegistry();
        $preferenceRegistry->register(
            original: PluggableService::class,
            replacement: PluginPreferredService::class,
        );

        $container = new Container($preferenceRegistry);
        $registry = new PluginRegistry();
        $interceptor = new PluginInterceptor($container, $registry, new InterceptorClassGenerator());
        $container->setPluginInterceptor($interceptor);

        $registry->register(new PluginDefinition(
            pluginClass: PluggableServicePlugin::class,
            targetClass: PluginPreferredService::class,
            beforeMethods: ['getValue' => ['pluginMethod' => 'beforeGetValue', 'sortOrder' => 10]],
        ));

        $instance = $container->get(PluggableService::class);

        expect($instance)->toBeInstanceOf(PluginInterceptedInterface::class);
    });
});

// Fixtures for end-to-end plugin interception tests
class E2eService
{
    public function greet(
        string $name,
    ): string {
        return "Hello, $name";
    }

    public function getValue(): string
    {
        return 'original';
    }
}

class E2eBeforePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function beforeGreet(
        string $name,
    ): ?array {
        return ['MODIFIED'];
    }
}

class E2eTrackingPlugin
{
    public bool $called = false;

    /** @noinspection PhpUnused - Invoked via reflection */
    public function beforeGetValue(): ?array
    {
        $this->called = true;

        return null;
    }
}

class E2eAfterPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function afterGetValue(
        string $result,
    ): string {
        return strtoupper($result);
    }
}

class E2eConcreteService
{
    public function compute(): string
    {
        return 'computed';
    }
}

class E2eReplacementService extends E2eConcreteService
{
    public function compute(): string
    {
        return 'replaced';
    }
}

class E2eConcretePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function afterCompute(
        string $result,
    ): string {
        return $result . '-plugged';
    }
}

describe('plugin interception - end to end', function (): void {
    it('fires before plugin when calling method on container-resolved object', function (): void {
        $container = new Container();
        $registry = new PluginRegistry();
        $interceptor = new PluginInterceptor($container, $registry, new InterceptorClassGenerator());
        $container->setPluginInterceptor($interceptor);

        $tracking = new E2eTrackingPlugin();
        $container->instance(E2eTrackingPlugin::class, $tracking);

        $registry->register(new PluginDefinition(
            pluginClass: E2eTrackingPlugin::class,
            targetClass: E2eService::class,
            beforeMethods: ['getValue' => ['pluginMethod' => 'beforeGetValue', 'sortOrder' => 10]],
        ));

        $instance = $container->get(E2eService::class);
        $instance->getValue();

        expect($tracking->called)->toBeTrue();
    });

    it('fires after plugin when calling method on container-resolved object', function (): void {
        $container = new Container();
        $registry = new PluginRegistry();
        $interceptor = new PluginInterceptor($container, $registry, new InterceptorClassGenerator());
        $container->setPluginInterceptor($interceptor);

        $registry->register(new PluginDefinition(
            pluginClass: E2eAfterPlugin::class,
            targetClass: E2eService::class,
            afterMethods: ['getValue' => ['pluginMethod' => 'afterGetValue', 'sortOrder' => 10]],
        ));

        $instance = $container->get(E2eService::class);
        $result = $instance->getValue();

        expect($result)->toBe('ORIGINAL');
    });

    it('passes modified arguments from before plugin to target method', function (): void {
        $container = new Container();
        $registry = new PluginRegistry();
        $interceptor = new PluginInterceptor($container, $registry, new InterceptorClassGenerator());
        $container->setPluginInterceptor($interceptor);

        $registry->register(new PluginDefinition(
            pluginClass: E2eBeforePlugin::class,
            targetClass: E2eService::class,
            beforeMethods: ['greet' => ['pluginMethod' => 'beforeGreet', 'sortOrder' => 10]],
        ));

        $instance = $container->get(E2eService::class);
        $result = $instance->greet('World');

        expect($result)->toBe('Hello, MODIFIED');
    });

    it('passes modified result from after plugin back to caller', function (): void {
        $container = new Container();
        $registry = new PluginRegistry();
        $interceptor = new PluginInterceptor($container, $registry, new InterceptorClassGenerator());
        $container->setPluginInterceptor($interceptor);

        $registry->register(new PluginDefinition(
            pluginClass: E2eAfterPlugin::class,
            targetClass: E2eService::class,
            afterMethods: ['getValue' => ['pluginMethod' => 'afterGetValue', 'sortOrder' => 10]],
        ));

        $instance = $container->get(E2eService::class);
        $result = $instance->getValue();

        expect($result)->toBe('ORIGINAL');
    });

    it('fires plugins on preference-resolved objects', function (): void {
        $preferenceRegistry = new PreferenceRegistry();
        $preferenceRegistry->register(
            original: E2eConcreteService::class,
            replacement: E2eReplacementService::class,
        );

        $container = new Container($preferenceRegistry);
        $registry = new PluginRegistry();
        $interceptor = new PluginInterceptor($container, $registry, new InterceptorClassGenerator());
        $container->setPluginInterceptor($interceptor);

        $registry->register(new PluginDefinition(
            pluginClass: E2eConcretePlugin::class,
            targetClass: E2eReplacementService::class,
            afterMethods: ['compute' => ['pluginMethod' => 'afterCompute', 'sortOrder' => 10]],
        ));

        $instance = $container->get(E2eConcreteService::class);
        $result = $instance->compute();

        expect($result)->toBe('replaced-plugged');
    });

    it('returns same proxied singleton on repeated resolves', function (): void {
        $container = new Container();
        $registry = new PluginRegistry();
        $interceptor = new PluginInterceptor($container, $registry, new InterceptorClassGenerator());
        $container->setPluginInterceptor($interceptor);
        $container->singleton(E2eService::class);

        $registry->register(new PluginDefinition(
            pluginClass: E2eAfterPlugin::class,
            targetClass: E2eService::class,
            afterMethods: ['getValue' => ['pluginMethod' => 'afterGetValue', 'sortOrder' => 10]],
        ));

        $proxy1 = $container->get(E2eService::class);
        $proxy2 = $container->get(E2eService::class);

        expect($proxy1)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and($proxy1)->toBe($proxy2);
    });
});

interface CountingServiceInterface {}

class CountingService implements CountingServiceInterface {}

class OtherResolvedService {}

class InstantiationTrackingService
{
    public static int $constructedCount = 0;

    public function __construct()
    {
        self::$constructedCount++;
    }
}

describe('resolvedInstances', function (): void {
    it('returns instances that have already been resolved', function (): void {
        $container = new Container();
        $container->singleton(SimpleClass::class);
        $instance = $container->get(SimpleClass::class);

        $resolved = $container->resolvedInstances();

        expect($resolved)->toHaveKey(SimpleClass::class)
            ->and($resolved[SimpleClass::class])->toBe($instance);
    });

    it('does not return bindings that have never been resolved', function (): void {
        $container = new Container();
        $container->singleton(SimpleClass::class);

        $resolved = $container->resolvedInstances();

        expect($resolved)->toBeEmpty();
    });

    it('does not instantiate anything when called', function (): void {
        $container = new Container();
        $container->singleton(InstantiationTrackingService::class);
        InstantiationTrackingService::$constructedCount = 0;

        $container->resolvedInstances();

        expect(InstantiationTrackingService::$constructedCount)->toBe(0);
    });

    it('returns an empty result for a fresh container', function (): void {
        $container = new Container();

        expect($container->resolvedInstances())->toBeEmpty();
    });

    it('allows filtering resolved instances by implemented interface', function (): void {
        $container = new Container();
        $container->singleton(CountingService::class);
        $container->singleton(OtherResolvedService::class);
        $countingService = $container->get(CountingService::class);
        $container->get(OtherResolvedService::class);

        $filtered = $container->resolvedInstances(CountingServiceInterface::class);

        expect($filtered)->toHaveCount(1)
            ->and($filtered[CountingService::class])->toBe($countingService);
    });
});

describe('enum parameters', function (): void {
    it('uses the default of an enum constructor parameter', function (): void {
        $instance = new Container()->get(NeedsEnumWithDefault::class);

        expect($instance->mode)->toBe(EnumParameterMode::Fast);
    });

    it('throws BindingException for a required enum constructor parameter', function (): void {
        try {
            new Container()->get(NeedsRequiredEnum::class);
            $exception = null;
        } catch (BindingException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(BindingException::class)
            ->and($exception->getMessage())->toContain(EnumParameterMode::class)
            ->and($exception->getContext())->toContain(NeedsRequiredEnum::class);
    });

    it('returns false from has() for an enum nothing provides', function (): void {
        $container = new Container();

        expect($container->has(EnumParameterMode::class))->toBeFalse();

        $container->instance(EnumParameterMode::class, EnumParameterMode::Slow);

        expect($container->has(EnumParameterMode::class))->toBeTrue();
    });

    it('uses the default of an enum parameter in call()', function (): void {
        $mode = new Container()->call(fn (EnumParameterMode $mode = EnumParameterMode::Slow) => $mode);

        expect($mode)->toBe(EnumParameterMode::Slow);
    });

    it('prefers a registered enum case over the default', function (): void {
        $container = new Container();
        $container->instance(EnumParameterMode::class, EnumParameterMode::Slow);

        expect($container->get(NeedsEnumWithDefault::class)->mode)->toBe(EnumParameterMode::Slow)
            ->and($container->call(fn (EnumParameterMode $mode = EnumParameterMode::Fast) => $mode))
            ->toBe(EnumParameterMode::Slow);
    });
});
