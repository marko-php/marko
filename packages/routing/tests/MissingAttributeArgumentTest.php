<?php

declare(strict_types=1);

use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Module\ModuleManifest;
use Marko\Routing\Attributes\FromQuery;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Attributes\RoutePrefix;
use Marko\Routing\Attributes\WithoutMiddleware;
use Marko\Routing\Exceptions\RouteException;
use Marko\Routing\RouteCacheContributor;
use Marko\Routing\RouteCollection;
use Marko\Routing\RouteCollector;
use Marko\Routing\RouteDiscovery;
use Test\MissingAttributeArgument\AppClassArgumentController;
use Test\MissingAttributeArgument\ChildClassAttributeController;
use Test\MissingAttributeArgument\ClassMiddlewareArgumentController;
use Test\MissingAttributeArgument\ClassPrefixArgumentController;
use Test\MissingAttributeArgument\ClassUnreadAttributeArgumentController;
use Test\MissingAttributeArgument\ClassWithoutMiddlewareArgumentController;
use Test\MissingAttributeArgument\InheritedActionAttributeController;
use Test\MissingAttributeArgument\MethodMiddlewareArgumentController;
use Test\MissingAttributeArgument\MethodUnreadAttributeArgumentController;
use Test\MissingAttributeArgument\MethodWithoutMiddlewareArgumentController;
use Test\MissingAttributeArgument\MisspelledArgumentController;
use Test\MissingAttributeArgument\MisspelledMethodAttributeController;
use Test\MissingAttributeArgument\NotInstalledArgumentController;
use Test\MissingAttributeArgument\OverridingActionAttributeController;
use Test\MissingAttributeArgument\ParentActionAttributeController;
use Test\MissingAttributeArgument\ParentClassAttributeController;
use Test\MissingAttributeArgument\ResolvesLabel;
use Test\MissingAttributeArgument\Tagged;
use Test\MissingAttributeArgument\UndefinedConstantArgumentController;
use Test\MissingAttributeArgument\UninstalledClassAttributeController;
use Test\MissingAttributeArgument\UninstalledClassChildController;
use Test\MissingAttributeArgument\UninstalledMethodAttributeController;
use Test\MissingAttributeArgument\UninstalledMethodChildController;

foreach ([
    'Tagged',
    'ResolvesLabel',
    'UndefinedConstantArgumentController',
    'UninstalledMethodAttributeController',
    'UninstalledClassAttributeController',
    'UninstalledClassChildController',
    'UninstalledMethodChildController',
    'MisspelledMethodAttributeController',
    'ParentClassAttributeController',
    'ChildClassAttributeController',
    'ParentActionAttributeController',
    'InheritedActionAttributeController',
    'OverridingActionAttributeController',
    'ClassMiddlewareArgumentController',
    'ClassWithoutMiddlewareArgumentController',
    'ClassPrefixArgumentController',
    'ClassUnreadAttributeArgumentController',
    'MethodMiddlewareArgumentController',
    'MethodWithoutMiddlewareArgumentController',
    'MethodUnreadAttributeArgumentController',
    'NotInstalledArgumentController',
    'MisspelledArgumentController',
    'AppClassArgumentController',
] as $fixture) {
    require_once __DIR__ . "/Fixtures/MissingAttributeArgument/$fixture.php";
}

/**
 * @param class-string $controller
 */
function missingAttributeArgumentFailure(
    string $controller,
): ?RouteException {
    try {
        new RouteDiscovery()->discoverFromClass($controller);
    } catch (RouteException $exception) {
        return $exception;
    }

    return null;
}

/**
 * One module of Fixtures/MissingAttributeArgumentModules, with its classes loaded.
 */
function loadMissingAttributeArgumentModule(
    string $module,
): ModuleManifest {
    $manifest = new ModuleManifest(
        name: 'test/missing-attribute-argument',
        version: '1.0.0',
        path: __DIR__ . "/Fixtures/MissingAttributeArgumentModules/$module",
    );

    // A subclass is loaded after the class it extends
    $files = glob("$manifest->path/src/*.php");
    sort($files);

    foreach ($files as $file) {
        require_once $file;
    }

    return $manifest;
}

/**
 * @param array<class-string, class-string> $replacements Preference parent => child
 */
function collectMissingAttributeArgumentRoutes(
    string $module,
    array $replacements = [],
): RouteCollection {
    $manifest = loadMissingAttributeArgumentModule($module);
    $registry = new PreferenceRegistry();

    foreach ($replacements as $parent => $child) {
        $registry->register($parent, $child);
    }

    return new RouteCollector($registry, new ClassFileParser())->collect([$manifest]);
}

/**
 * @param array<class-string, class-string> $replacements Preference parent => child
 */
function missingAttributeArgumentCollectFailure(
    string $module,
    array $replacements = [],
): ?RouteException {
    try {
        collectMissingAttributeArgumentRoutes($module, $replacements);
    } catch (RouteException $exception) {
        return $exception;
    }

    return null;
}

it('throws when an argument of a method attribute names a class that does not exist', function (
    string $controller,
    string $missingClass,
): void {
    $exception = missingAttributeArgumentFailure($controller);

    expect($exception)->toBeInstanceOf(RouteException::class)
        ->and($exception?->getMessage())
        ->toBe(
            "Class '$missingClass' not found while reading attribute '#[" . Get::class . "]' on '$controller::reports()'",
        )
        ->and($exception?->getSuggestion())
        ->toBe("Install the package that provides '$missingClass', or fix its name in the attribute argument")
        ->and($exception?->getPrevious())->toBeInstanceOf(Error::class);
})->with([
    'a Marko package that is not installed' => [
        NotInstalledArgumentController::class,
        'Marko\NonExistentPackage\Names',
    ],
    'a misspelled class of an installed Marko package' => [
        MisspelledArgumentController::class,
        'Marko\Routing\Misspelled\Names',
    ],
    'an app class' => [
        AppClassArgumentController::class,
        'Test\MissingAttributeArgument\Absent\Names',
    ],
]);

it('throws for a missing class in an argument of every kind of method attribute', function (
    string $controller,
    string $action,
    string $attribute,
): void {
    $exception = missingAttributeArgumentFailure($controller);

    expect($exception)->toBeInstanceOf(RouteException::class)
        ->and($exception?->getMessage())
        ->toBe(
            "Class 'Marko\\NonExistentPackage\\Names' not found while reading attribute '#[$attribute]' on '$controller::$action()'",
        );
})->with([
    'Middleware' => [MethodMiddlewareArgumentController::class, 'timing', Middleware::class],
    'WithoutMiddleware written after the route attribute' => [
        MethodWithoutMiddlewareArgumentController::class,
        'logging',
        WithoutMiddleware::class,
    ],
    'an attribute the router does not read' => [MethodUnreadAttributeArgumentController::class, 'tagged', Tagged::class],
]);

it('throws when an argument of a class attribute names a class that does not exist', function (
    string $controller,
    string $attribute,
): void {
    $exception = missingAttributeArgumentFailure($controller);

    expect($exception)->toBeInstanceOf(RouteException::class)
        ->and($exception?->getMessage())
        ->toBe(
            "Class 'Marko\\NonExistentPackage\\Names' not found while reading attribute '#[$attribute]' on controller '$controller'",
        )
        ->and($exception?->getPrevious())->toBeInstanceOf(Error::class);
})->with([
    'Middleware' => [ClassMiddlewareArgumentController::class, Middleware::class],
    'WithoutMiddleware' => [ClassWithoutMiddlewareArgumentController::class, WithoutMiddleware::class],
    'RoutePrefix' => [ClassPrefixArgumentController::class, RoutePrefix::class],
    'an attribute the router does not read' => [ClassUnreadAttributeArgumentController::class, Tagged::class],
]);

it('names the parent controller when the argument is on an attribute the parent declares', function (
    string $child,
    string $location,
): void {
    $exception = missingAttributeArgumentFailure($child);

    expect($exception)->toBeInstanceOf(RouteException::class)
        ->and($exception?->getMessage())
        ->toBe(
            "Class 'Marko\\NonExistentPackage\\Names' not found while reading attribute '#[" . Tagged::class . "]' on $location",
        );
})->with([
    'class attribute' => [
        ChildClassAttributeController::class,
        "controller '" . ParentClassAttributeController::class . "'",
    ],
    'overridden action' => [
        OverridingActionAttributeController::class,
        "'" . ParentActionAttributeController::class . "::index()'",
    ],
    'inherited action that is not overridden' => [
        InheritedActionAttributeController::class,
        "'" . ParentActionAttributeController::class . "::index()'",
    ],
]);

it('throws when a method attribute is a misspelled class of an installed Marko package', function (): void {
    $exception = missingAttributeArgumentFailure(MisspelledMethodAttributeController::class);

    expect($exception)->toBeInstanceOf(RouteException::class)
        ->and($exception?->getMessage())
        ->toBe(
            "Attribute class 'Marko\\Routing\\Attributes\\Gett' not found on controller '" . MisspelledMethodAttributeController::class . "'",
        );
});

it('throws for an attribute from a Marko package that is not installed', function (
    string $controller,
    string $declaringController,
): void {
    $exception = missingAttributeArgumentFailure($controller);

    expect($exception)->toBeInstanceOf(RouteException::class)
        ->and($exception?->getMessage())
        ->toBe(
            "Attribute class 'Marko\\NonExistentPackage\\Attributes\\SomeAttribute' not found on controller '$declaringController'",
        );
})->with([
    'on a class' => [UninstalledClassAttributeController::class, UninstalledClassAttributeController::class],
    'on the parent class' => [UninstalledClassChildController::class, UninstalledClassAttributeController::class],
    'on a method' => [UninstalledMethodAttributeController::class, UninstalledMethodAttributeController::class],
    'on the action a child overrides' => [
        UninstalledMethodChildController::class,
        UninstalledMethodAttributeController::class,
    ],
]);

it('rethrows an argument error that is not about a missing class', function (): void {
    $discover = fn (): array => new RouteDiscovery()->discoverFromClass(UndefinedConstantArgumentController::class);

    expect($discover)->toThrow(Error::class, 'Undefined constant');
});

it(
    'throws for a controller whose only route attribute has an argument that names a class that does not exist',
    function (
        string $module,
        string $controller,
        string $missingClass,
    ): void {
        $exception = missingAttributeArgumentCollectFailure($module);

        expect($exception)->toBeInstanceOf(RouteException::class)
            ->and($exception?->getMessage())
            ->toBe(
                "Class '$missingClass' not found while reading attribute '#[" . Get::class . "]' on '$controller::reports()'",
            );
    },
)->with([
    'a Marko class' => [
        'MarkoClassOnlyRoute',
        'Test\MissingAttributeArgumentModules\MarkoClassOnlyRoute\ReportsController',
        'Marko\NonExistentPackage\Names',
    ],
    'an app class' => [
        'AppClassOnlyRoute',
        'Test\MissingAttributeArgumentModules\AppClassOnlyRoute\ReportsController',
        'Test\MissingAttributeArgumentModules\Absent\Names',
    ],
]);

it(
    'throws for a preference controller when an attribute argument of its action names a class that does not exist',
    function (
        string $module,
        string $attribute,
        string $declaringController,
    ): void {
        $namespace = "Test\\MissingAttributeArgumentModules\\$module";
        $exception = missingAttributeArgumentCollectFailure(
            $module,
            ["$namespace\\BaseController" => "$namespace\\ChildController"],
        );

        expect($exception)->toBeInstanceOf(RouteException::class)
            ->and($exception?->getMessage())
            ->toBe(
                "Class 'Marko\\NonExistentPackage\\Names' not found while reading attribute '#[$attribute]' on '$namespace\\$declaringController::index()'",
            );
    },
)->with([
    'the parent route attribute has the argument and the action is not overridden' => [
        'ParentRouteArgument',
        Get::class,
        'BaseController',
    ],
    'the override has InheritRoute and a second attribute with the argument' => [
        'InheritedRouteArgument',
        Tagged::class,
        'ChildController',
    ],
]);

it('throws when an argument of a parameter attribute names a class that does not exist', function (
    string $module,
    string $attribute,
    string $parameter,
    string $declaringController,
    bool $preference,
): void {
    $namespace = "Test\\MissingAttributeArgumentModules\\$module";
    $exception = missingAttributeArgumentCollectFailure(
        $module,
        $preference ? ["$namespace\\BaseController" => "$namespace\\ChildController"] : [],
    );

    expect($exception)->toBeInstanceOf(RouteException::class)
        ->and($exception?->getMessage())
        ->toBe(
            "Class 'Marko\\NonExistentPackage\\Names' not found while reading attribute '#[$attribute]' on parameter '\$$parameter' of '$namespace\\$declaringController::show()'",
        );
})->with([
    'an attribute that implements ResolvesParameterInterface' => [
        'ResolverParameterArgument',
        ResolvesLabel::class,
        'label',
        'ReportsController',
        false,
    ],
    'FromQuery' => [
        'QueryParameterArgument',
        FromQuery::class,
        'page',
        'ReportsController',
        false,
    ],
    'an attribute on a parameter of an inherited action that is not overridden' => [
        'InheritedParameterArgument',
        FromQuery::class,
        'page',
        'BaseController',
        true,
    ],
]);

it('ignores an argument on a parameter of a method without a route', function (): void {
    $routes = collectMissingAttributeArgumentRoutes('UnroutedParameterArgument')->all();

    expect($routes)->toHaveCount(1)
        ->and($routes[0]->action)->toBe('reports')
        ->and($routes[0]->path)->toBe('/maa/collect/reports');
});

it('throws while the route cache is compiled', function (): void {
    $contributor = new RouteCacheContributor(
        new RouteCollector(new PreferenceRegistry(), new ClassFileParser()),
    );
    $modules = [loadMissingAttributeArgumentModule('MarkoClassOnlyRoute')];
    $compile = fn (): array => $contributor->compile($modules);

    expect($compile)->toThrow(RouteException::class, "Class 'Marko\\NonExistentPackage\\Names' not found");
});

it('throws for a controller whose only route attribute does not exist', function (
    string $module,
    string $attribute,
    string $suggestion,
): void {
    $exception = null;

    try {
        collectMissingAttributeArgumentRoutes($module);
    } catch (ModuleException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(ModuleException::class)
        ->and($exception?->getMessage())->toContain("Attribute class '$attribute' on ")
        ->and($exception?->getMessage())->toEndWith(' does not exist')
        ->and($exception?->getSuggestion())->toContain($suggestion);
})->with([
    'a misspelled name' => [
        'MisspelledOnlyRoute',
        'Marko\Routing\Attributes\Gett',
        'fix it',
    ],
    'a missing use line' => [
        'MissingUseOnlyRoute',
        'Test\MissingAttributeArgumentModules\MissingUseOnlyRoute\Get',
        'use Marko\Routing\Attributes\Get;',
    ],
]);
