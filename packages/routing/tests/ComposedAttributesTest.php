<?php

declare(strict_types=1);

use Marko\Core\Container\PreferenceRegistry;
use Marko\Routing\Controller\MissingUseMarkoController;
use Marko\Routing\Exceptions\RouteException;
use Marko\Routing\PreferenceRouteResolver;
use Marko\Routing\RouteDefinition;
use Marko\Routing\RouteDiscovery;
use Test\ComposedAttributes\ApiPrefixedController;
use Test\ComposedAttributes\DisableChildController;
use Test\ComposedAttributes\DisableParentController;
use Test\ComposedAttributes\ExcludingController;
use Test\ComposedAttributes\HiddenRouteController;
use Test\ComposedAttributes\InheritChildController;
use Test\ComposedAttributes\MergedClassController;
use Test\ComposedAttributes\MergedMethodController;
use Test\ComposedAttributes\OverrideChildController;
use Test\ComposedAttributes\SignedInChildController;
use Test\ComposedAttributes\SignedInClassController;
use Test\ComposedAttributes\SignedInMethodController;
use Test\ComposedAttributes\TwoPrefixesController;
use Test\ComposedAttributesBroken\BrokenParentAttribute;
use Test\ComposedAttributesBroken\BrokenParentClassController;
use Test\ComposedAttributesMissing\MissingUseChildController;
use Test\ComposedAttributesMissing\MissingUseController;
use Test\ComposedAttributesMissing\MissingUseParentController;
use Test\ComposedAttributesOptional\OptionalParentAttribute;
use Test\ComposedAttributesOptional\OptionalParentMethodController;
use Test\ComposedAttributesUninstalled\UninstalledMarkoAttributeController;
use Test\InheritedMethodMiddleware\AuditMiddleware;
use Test\InheritedMethodMiddleware\GuardMiddleware;
use Test\StatelessModule\RouteOnlyMiddleware;

foreach ([
    'StatelessModule/src/AbstractRecordingMiddleware',
    'InheritedMethodMiddleware/src/GuardMiddleware',
    'InheritedMethodMiddleware/src/AuditMiddleware',
    'ComposedAttributes/SignedIn',
    'ComposedAttributes/SignedInClassController',
    'StatelessModule/src/RouteOnlyMiddleware',
    'ComposedAttributes/SignedInMethodController',
    'ComposedAttributes/MergedClassController',
    'ComposedAttributes/MergedMethodController',
    'ComposedAttributes/WithoutAudit',
    'ComposedAttributes/WithoutGuard',
    'ComposedAttributes/ExcludingController',
    'ComposedAttributes/SignedInParentController',
    'ComposedAttributes/SignedInChildController',
    'ComposedAttributes/OverrideParentController',
    'ComposedAttributes/OverrideChildController',
    'ComposedAttributes/ApiPrefix',
    'ComposedAttributes/ApiPrefixedController',
    'ComposedAttributes/TwoPrefixesController',
    'ComposedAttributes/Hidden',
    'ComposedAttributes/HiddenRouteController',
    'ComposedAttributes/DisableParentController',
    'ComposedAttributes/Missing/MissingUseController',
    'ComposedAttributes/Missing/MissingUseParentController',
    'ComposedAttributes/Missing/MissingUseChildController',
    'ComposedAttributes/Missing/BrokenParentClassController',
    'ComposedAttributes/Missing/MissingUseMarkoController',
    'ComposedAttributes/Missing/UninstalledMarkoAttributeController',
    'ComposedAttributes/Missing/OptionalParentMethodController',
    'ComposedAttributes/DisableChildController',
    'ComposedAttributes/KeepParentRoute',
    'ComposedAttributes/InheritChildController',
] as $fixture) {
    require_once __DIR__ . "/Fixtures/$fixture.php";
}

it('applies a Middleware subclass on a class to every route of that class', function (): void {
    $routes = (new RouteDiscovery())->discoverFromClass(SignedInClassController::class);

    expect($routes)->toHaveCount(2)
        ->and($routes[0]->middleware)->toBe([GuardMiddleware::class, AuditMiddleware::class])
        ->and($routes[1]->middleware)->toBe([GuardMiddleware::class, AuditMiddleware::class]);
});

it('applies a Middleware subclass on a method to that route', function (): void {
    $routes = [];

    foreach ((new RouteDiscovery())->discoverFromClass(SignedInMethodController::class) as $route) {
        $routes[$route->action] = $route;
    }

    expect($routes['private']->middleware)->toBe([GuardMiddleware::class, AuditMiddleware::class])
        ->and($routes['public']->middleware)->toBeEmpty();
});

it(
    'merges a Middleware subclass and a plain Middleware on one class in declaration order without duplicates',
    function (): void {
        $routes = (new RouteDiscovery())->discoverFromClass(MergedClassController::class);

        expect($routes[0]->middleware)->toBe([
            RouteOnlyMiddleware::class,
            AuditMiddleware::class,
            GuardMiddleware::class,
        ]);
    },
);

it(
    'merges a Middleware subclass and a plain Middleware on one method in declaration order without duplicates',
    function (): void {
        $routes = (new RouteDiscovery())->discoverFromClass(MergedMethodController::class);

        expect($routes[0]->middleware)->toBe([
            RouteOnlyMiddleware::class,
            AuditMiddleware::class,
            GuardMiddleware::class,
        ]);
    },
);

it('removes middleware with a WithoutMiddleware subclass', function (): void {
    $routes = [];

    foreach ((new RouteDiscovery())->discoverFromClass(ExcludingController::class) as $route) {
        $routes[$route->action] = $route;
    }

    expect($routes['both']->withoutMiddleware)->toBe([AuditMiddleware::class, GuardMiddleware::class])
        ->and($routes['classOnly']->withoutMiddleware)->toBe([AuditMiddleware::class]);
});

it('inherits a Middleware subclass from a parent controller', function (): void {
    $routes = (new RouteDiscovery())->discoverFromClass(SignedInChildController::class);

    expect($routes[0]->middleware)->toBe([GuardMiddleware::class, AuditMiddleware::class]);
});

it(
    'keeps Middleware and WithoutMiddleware subclasses of a parent action on an overriding action',
    function (): void {
        $route = (new RouteDiscovery())->discoverFromClass(OverrideChildController::class)[0];

        expect($route->middleware)->toBe([GuardMiddleware::class, AuditMiddleware::class])
            ->and($route->withoutMiddleware)->toBe([AuditMiddleware::class]);
    },
);

it('prefixes paths and names with a RoutePrefix subclass', function (): void {
    $route = (new RouteDiscovery())->discoverFromClass(ApiPrefixedController::class)[0];

    expect($route->path)->toBe('/api/v1/things')
        ->and($route->name)->toBe('api.v1.things');
});

it('throws when one class has two prefix attributes', function (): void {
    expect(fn () => (new RouteDiscovery())->discoverFromClass(TwoPrefixesController::class))
        ->toThrow(RouteException::class, TwoPrefixesController::class);
});

it('skips a route disabled with a DisableRoute subclass', function (): void {
    $routes = (new RouteDiscovery())->discoverFromClass(HiddenRouteController::class);

    expect($routes)->toHaveCount(1)
        ->and($routes[0]->action)->toBe('shown');
});

/**
 * Routes a controller resolves to, keyed by action name.
 *
 * @param class-string $controller
 * @param array<class-string, class-string> $replacements parent => child
 * @return array<string, RouteDefinition>
 */
function composedAttributesResolvedRoutes(
    string $controller,
    array $replacements,
): array {
    $registry = new PreferenceRegistry();

    foreach ($replacements as $parent => $child) {
        $registry->register($parent, $child);
    }

    $routes = [];

    foreach ((new PreferenceRouteResolver($registry, new RouteDiscovery()))->resolveRoutes($controller) as $route) {
        $routes[$route->action] = $route;
    }

    return $routes;
}

it('removes an inherited route when the override has a DisableRoute subclass', function (): void {
    $routes = composedAttributesResolvedRoutes(
        DisableChildController::class,
        [DisableParentController::class => DisableChildController::class],
    );

    expect(array_keys($routes))->toBe(['keep']);
});

it('keeps the parent route when the override has an InheritRoute subclass', function (): void {
    $routes = composedAttributesResolvedRoutes(
        InheritChildController::class,
        [DisableParentController::class => InheritChildController::class],
    );

    expect(array_keys($routes))->toBe(['edit', 'keep'])
        ->and($routes['edit']->controller)->toBe(InheritChildController::class)
        ->and($routes['edit']->path)->toBe('/ca/disable/edit');
});

/**
 * The RouteException that route discovery throws for a controller, or null when it throws none.
 *
 * @param class-string $controller
 */
function composedAttributesDiscoveryFailure(
    string $controller,
): ?RouteException {
    try {
        (new RouteDiscovery())->discoverFromClass($controller);
    } catch (RouteException $exception) {
        return $exception;
    }

    return null;
}

/**
 * Runs the callback while the given class is loaded on demand from a fixture file.
 *
 * The router loads the class more than once, and the load fails each time, so the file is
 * included with require, not require_once.
 *
 * @param class-string $className
 * @param Closure(): ?RouteException $callback
 */
function composedAttributesWithOnDemandClass(
    string $className,
    string $file,
    Closure $callback,
): ?RouteException {
    $autoloader = static function (string $requested) use ($className, $file): void {
        if ($requested === $className) {
            require $file;
        }
    };
    spl_autoload_register($autoloader);

    try {
        return $callback();
    } finally {
        spl_autoload_unregister($autoloader);
    }
}

it('throws when the class of a class-level attribute cannot be found', function (): void {
    $exception = composedAttributesDiscoveryFailure(MissingUseController::class);

    expect($exception)->toBeInstanceOf(RouteException::class)
        ->and($exception?->getMessage())
        ->toContain('Test\ComposedAttributesMissing\SignedIn')
        ->toContain(MissingUseController::class)
        ->and($exception?->getSuggestion())
        ->toContain('use statement')
        ->not->toContain('composer require');
});

it('names the parent controller when the class of its class-level attribute cannot be found', function (): void {
    $exception = composedAttributesDiscoveryFailure(MissingUseChildController::class);

    expect($exception)->toBeInstanceOf(RouteException::class)
        ->and($exception?->getMessage())
        ->toContain(MissingUseParentController::class)
        ->not->toContain(MissingUseChildController::class);
});

it('throws when the parent class of a class-level attribute cannot be found', function (): void {
    $exception = composedAttributesWithOnDemandClass(
        BrokenParentAttribute::class,
        __DIR__ . '/Fixtures/ComposedAttributes/Missing/BrokenParentAttribute.php',
        fn (): ?RouteException => composedAttributesDiscoveryFailure(BrokenParentClassController::class),
    );

    expect($exception)->toBeInstanceOf(RouteException::class)
        ->and($exception?->getMessage())
        ->toContain('Marko\NonExistentPackage\Attributes\MissingBase')
        ->toContain(BrokenParentClassController::class)
        ->and($exception?->getPrevious())->toBeInstanceOf(Error::class);
});

it('throws for a method attribute whose parent class is in a Marko package that is not installed', function (): void {
    $exception = composedAttributesWithOnDemandClass(
        OptionalParentAttribute::class,
        __DIR__ . '/Fixtures/ComposedAttributes/Missing/OptionalParentAttribute.php',
        fn (): ?RouteException => composedAttributesDiscoveryFailure(OptionalParentMethodController::class),
    );

    expect($exception)->toBeInstanceOf(RouteException::class)
        ->and($exception?->getMessage())
        ->toContain(OptionalParentAttribute::class)
        ->toContain(OptionalParentMethodController::class);
});

it('ignores a class-level attribute from a Marko package that is not installed', function (): void {
    $routes = (new RouteDiscovery())->discoverFromClass(UninstalledMarkoAttributeController::class);

    expect($routes)->toHaveCount(1)
        ->and($routes[0]->path)->toBe('/ca/uninstalled/index');
});

it(
    'throws when a controller in an installed Marko package uses a class-level attribute without importing it',
    function (): void {
        $exception = composedAttributesDiscoveryFailure(MissingUseMarkoController::class);

        expect($exception)->toBeInstanceOf(RouteException::class)
            ->and($exception?->getMessage())
            ->toContain('Marko\Routing\Controller\RoutePrefix')
            ->toContain(MissingUseMarkoController::class);
    },
);
