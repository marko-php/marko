<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Plugin\AbstractInterfaceInterceptor;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginInterception;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;

// All fixture names start with IRN_<Key>_. A generated class keeps its name for the whole process, so
// each test row declares types of its own through irnDeclareInterface().
//
// Per key: Service (an interface with a method of the row's name and describe()) and Impl, which
// implements it. The plugin is on describe().

class IRN_Plugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function describe(
        string $result,
    ): string {
        return $result . '!';
    }
}

/**
 * Declare the interface and class of one test row: the interface declares `$method(string $value): string`
 * and describe(), and the class returns 'target:' and the value for the first and 'd' for the second.
 */
function irnDeclareInterface(
    string $key,
    string $method,
): void {
    if (interface_exists("IRN_{$key}_Service")) {
        return;
    }

    eval(<<<PHP
        interface IRN_{$key}_Service
        {
            public function $method(string \$value): string;

            public function describe(): string;
        }

        class IRN_{$key}_Impl implements IRN_{$key}_Service
        {
            public function $method(string \$value): string { return 'target:' . \$value; }

            public function describe(): string { return 'd'; }
        }
        PHP);
}

/**
 * A container that wraps the service of $key in an interceptor, with a plugin on describe().
 */
function irnContainer(
    string $key,
): Container {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: IRN_Plugin::class,
        targetClass: "IRN_{$key}_Service",
        afterMethods: ['describe' => ['pluginMethod' => 'describe', 'sortOrder' => 10]],
    ));
    $container = new Container();
    $container->setPluginInterceptor(
        new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
    );
    $container->bind("IRN_{$key}_Service", "IRN_{$key}_Impl");

    return $container;
}

/**
 * The exception that get() throws for the service of $key, or null when it throws nothing.
 */
function irnThrown(
    string $key,
): ?PluginException {
    try {
        irnContainer($key)->get("IRN_{$key}_Service");
    } catch (PluginException $e) {
        return $e;
    }

    return null;
}

/**
 * Every method of the parent class of the interface wrappers, private ones too, by name, with whether
 * it is private.
 *
 * @return array<string, array{string, bool}>
 */
function irnInterceptorMethods(): array
{
    $rows = [];

    foreach (new ReflectionClass(AbstractInterfaceInterceptor::class)->getMethods() as $method) {
        $rows[$method->getName()] = [$method->getName(), $method->isPrivate()];
    }

    return $rows;
}

it('never ends in a fatal error when a plugged interface has a method the interceptor uses', function (
    string $method,
    bool $private,
): void {
    irnDeclareInterface($method, $method);

    if ($private) {
        $service = irnContainer($method)->get("IRN_{$method}_Service");

        expect($service->$method('x'))->toBe('target:x')
            ->and($service->describe())->toBe('d!');

        return;
    }

    $exception = irnThrown($method);

    expect($exception)->toBeInstanceOf(PluginException::class)
        ->and($exception->getMessage())->toContain("IRN_{$method}_Service")
        ->toContain($method);
})->with(irnInterceptorMethods(...));

it('refuses such a method name in another case', function (): void {
    irnDeclareInterface('OtherCase', 'KEEPinterceptor');

    $exception = irnThrown('OtherCase');

    expect($exception)->toBeInstanceOf(PluginException::class)
        ->and($exception->getMessage())->toContain('IRN_OtherCase_Service')
        ->toContain('KEEPinterceptor');
});

it('refuses such a method that the plugged interface inherits from a parent', function (): void {
    eval(<<<'PHP'
        interface IRN_Inherited_Parent
        {
            public function keepInterceptor(string $value): string;
        }

        interface IRN_Inherited_Service extends IRN_Inherited_Parent
        {
            public function describe(): string;
        }

        class IRN_Inherited_Impl implements IRN_Inherited_Service
        {
            public function keepInterceptor(string $value): string { return $value; }

            public function describe(): string { return 'd'; }
        }
        PHP);

    $exception = irnThrown('Inherited');

    expect($exception)->toBeInstanceOf(PluginException::class)
        ->and($exception->getMessage())->toContain('IRN_Inherited_Service')
        ->toContain('keepInterceptor');
});

it('refuses a plugged interface with a static method or a constructor', function (
    string $key,
    string $declaration,
    string $implementation,
    string $method,
): void {
    eval(<<<PHP
        interface IRN_{$key}_Service
        {
            $declaration

            public function describe(): string;
        }

        class IRN_{$key}_Impl implements IRN_{$key}_Service
        {
            $implementation

            public function describe(): string { return 'd'; }
        }
        PHP);

    $exception = irnThrown($key);

    expect($exception)->toBeInstanceOf(PluginException::class)
        ->and($exception->getMessage())->toContain("IRN_{$key}_Service")
        ->toContain($method);
})->with([
    'static method' => [
        'StaticMethod',
        'public static function make(): string;',
        'public static function make(): string { return "m"; }',
        'make',
    ],
    'constructor' => [
        'Constructor',
        'public function __construct();',
        'public function __construct() {}',
        '__construct',
    ],
]);

/**
 * The exception that get() throws for the class IRN_<Key>_Subject, which has a plugin on describe(), or
 * null when it throws nothing.
 */
function irnThrownForClass(
    string $key,
): ?PluginException {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: IRN_Plugin::class,
        targetClass: "IRN_{$key}_Subject",
        afterMethods: ['describe' => ['pluginMethod' => 'describe', 'sortOrder' => 10]],
    ));
    $container = new Container();
    $container->setPluginInterceptor(
        new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
    );

    try {
        $container->get("IRN_{$key}_Subject");
    } catch (PluginException $e) {
        return $e;
    }

    return null;
}

/**
 * Every method of the interception trait, private ones too, by name.
 *
 * @return array<string, array{string}>
 */
function irnTraitMethods(): array
{
    $rows = [];

    foreach (new ReflectionClass(PluginInterception::class)->getMethods() as $method) {
        $rows[$method->getName()] = [$method->getName()];
    }

    return $rows;
}

it('refuses a plugin on a class with a method the interceptor uses', function (string $method): void {
    $key = 'Method' . $method;

    eval(<<<PHP
        class IRN_{$key}_Subject
        {
            public function $method(string \$value): string { return \$value; }

            public function describe(): string { return 'd'; }
        }
        PHP);

    $exception = irnThrownForClass($key);

    expect($exception)->toBeInstanceOf(PluginException::class)
        ->and($exception->getMessage())->toContain("IRN_{$key}_Subject")
        ->toContain($method);
})->with(irnTraitMethods(...));

/**
 * Every property of the interception trait, private ones too, by name.
 *
 * @return array<string, array{string}>
 */
function irnTraitProperties(): array
{
    $rows = [];

    foreach (new ReflectionClass(PluginInterception::class)->getProperties() as $property) {
        $rows[$property->getName()] = [$property->getName()];
    }

    return $rows;
}

it('refuses a plugin on a class with a property the interceptor uses', function (string $property): void {
    $key = 'Property' . $property;

    eval(<<<PHP
        class IRN_{$key}_Subject
        {
            public string \$$property = 'x';

            public function describe(): string { return 'd'; }
        }
        PHP);

    $exception = irnThrownForClass($key);

    expect($exception)->toBeInstanceOf(PluginException::class)
        ->and($exception->getMessage())->toContain("IRN_{$key}_Subject")
        ->toContain($property);
})->with(irnTraitProperties(...));

it('refuses a reserved method whose signature matches the interceptor\'s', function (
    string $key,
    bool $onClass,
): void {
    if ($onClass) {
        eval(<<<PHP
            class IRN_{$key}_Subject
            {
                public function getPluginTarget(): object { return \$this; }

                public function describe(): string { return 'd'; }
            }
            PHP);
    } else {
        eval(<<<PHP
            interface IRN_{$key}_Service
            {
                public function getPluginTarget(): object;

                public function describe(): string;
            }

            class IRN_{$key}_Impl implements IRN_{$key}_Service
            {
                public function getPluginTarget(): object { return \$this; }

                public function describe(): string { return 'd'; }
            }
            PHP);
    }

    $exception = $onClass
        ? irnThrownForClass($key)
        : irnThrown($key);

    expect($exception)->toBeInstanceOf(PluginException::class)
        ->and($exception->getMessage())->toContain($onClass ? "IRN_{$key}_Subject" : "IRN_{$key}_Service")
        ->toContain('getPluginTarget');
})->with([
    'plugged interface' => ['SameSignatureInterface', false],
    'class' => ['SameSignatureClass', true],
]);

it('leaves out another interface that declares a constructor', function (
    string $key,
    string $declarations,
): void {
    eval(<<<PHP
        interface IRN_{$key}_Service
        {
            public function describe(): string;
        }

        $declarations

        class IRN_{$key}_Impl implements IRN_{$key}_Service, IRN_{$key}_Other
        {
            public function __construct() {}

            public function describe(): string { return 'd'; }
        }
        PHP);

    $service = irnContainer($key)->get("IRN_{$key}_Service");

    expect($service)->not->toBeInstanceOf("IRN_{$key}_Other")
        ->and($service->describe())->toBe('d!');
})->with([
    'declared' => [
        'OtherConstructor',
        'interface IRN_OtherConstructor_Other { public function __construct(); }',
    ],
    'inherited' => [
        'OtherInheritedConstructor',
        'interface IRN_OtherInheritedConstructor_Base { public function __construct(); }'
        . ' interface IRN_OtherInheritedConstructor_Other extends IRN_OtherInheritedConstructor_Base {}',
    ],
]);

it('keeps leaving out another interface with a method the interceptor uses', function (
    string $key,
    string $method,
): void {
    eval(<<<PHP
        interface IRN_{$key}_Service
        {
            public function describe(): string;
        }

        interface IRN_{$key}_Other
        {
            public function $method(string \$value): string;
        }

        class IRN_{$key}_Impl implements IRN_{$key}_Service, IRN_{$key}_Other
        {
            public function $method(string \$value): string { return \$value; }

            public function describe(): string { return 'd'; }
        }
        PHP);

    $service = irnContainer($key)->get("IRN_{$key}_Service");

    expect($service)->not->toBeInstanceOf("IRN_{$key}_Other")
        ->and($service->describe())->toBe('d!');
})->with([
    'public' => ['OtherPublicMethod', 'getPluginTarget'],
    'protected' => ['OtherProtectedMethod', 'keepInterceptor'],
]);
