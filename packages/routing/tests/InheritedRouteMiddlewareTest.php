<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Module\ModuleManifest;
use Marko\Routing\Http\Request;
use Marko\Routing\PreferenceRouteResolver;
use Marko\Routing\RouteDefinition;
use Marko\Routing\RouteDiscovery;
use Marko\Routing\Router;
use Marko\Routing\RoutingBootstrapper;
use Test\InheritedMethodMiddleware\AuditMiddleware;
use Test\InheritedMethodMiddleware\ChildFive;
use Test\InheritedMethodMiddleware\ChildOne;
use Test\InheritedMethodMiddleware\ChildSeven;
use Test\InheritedMethodMiddleware\ChildSix;
use Test\InheritedMethodMiddleware\ChildThree;
use Test\InheritedMethodMiddleware\ChildTwo;
use Test\InheritedMethodMiddleware\Grandparent;
use Test\InheritedMethodMiddleware\GrandparentSeven;
use Test\InheritedMethodMiddleware\GuardMiddleware;
use Test\InheritedMethodMiddleware\Middle;
use Test\InheritedMethodMiddleware\MiddleSeven;
use Test\InheritedMethodMiddleware\ParentFive;
use Test\InheritedMethodMiddleware\ParentOne;
use Test\InheritedMethodMiddleware\ParentThree;
use Test\InheritedMethodMiddleware\ParentTwo;
use Test\InheritedMethodMiddlewareExcluded\ChildFour;
use Test\InheritedMethodMiddlewareExcluded\ParentFour;
use Test\InheritRouteMiddleware\ChildFive as InheritChildFive;
use Test\InheritRouteMiddleware\ChildFour as InheritChildFour;
use Test\InheritRouteMiddleware\ChildOne as InheritChildOne;
use Test\InheritRouteMiddleware\ChildThree as InheritChildThree;
use Test\InheritRouteMiddleware\ChildTwo as InheritChildTwo;
use Test\InheritRouteMiddleware\ParentFive as InheritParentFive;
use Test\InheritRouteMiddleware\ParentFour as InheritParentFour;
use Test\InheritRouteMiddleware\ParentOne as InheritParentOne;
use Test\InheritRouteMiddleware\ParentThree as InheritParentThree;
use Test\InheritRouteMiddleware\ParentTwo as InheritParentTwo;
use Test\StatelessModule\AbstractRecordingMiddleware;
use Test\StatelessModule\FirstGlobalMiddleware;
use Test\StatelessModule\RouteOnlyMiddleware;
use Test\StatelessModule\SecondGlobalMiddleware;

foreach (['AbstractRecordingMiddleware', 'FirstGlobalMiddleware', 'SecondGlobalMiddleware', 'RouteOnlyMiddleware'] as $fixture) {
    require_once __DIR__ . "/Fixtures/StatelessModule/src/$fixture.php";
}

foreach ([
    'InheritedMethodMiddleware/src/GuardMiddleware',
    'InheritedMethodMiddleware/src/AuditMiddleware',
    'InheritedMethodMiddleware/src/ParentOne',
    'InheritedMethodMiddleware/src/ChildOne',
    'InheritedMethodMiddleware/src/ParentTwo',
    'InheritedMethodMiddleware/src/ChildTwo',
    'InheritedMethodMiddleware/src/ParentThree',
    'InheritedMethodMiddleware/src/ChildThree',
    'InheritedMethodMiddleware/src/ParentFive',
    'InheritedMethodMiddleware/src/ChildFive',
    'InheritedMethodMiddleware/src/Grandparent',
    'InheritedMethodMiddleware/src/Middle',
    'InheritedMethodMiddleware/src/ChildSix',
    'InheritedMethodMiddleware/src/GrandparentSeven',
    'InheritedMethodMiddleware/src/MiddleSeven',
    'InheritedMethodMiddleware/src/ChildSeven',
    'InheritedMethodMiddlewareExcluded/src/ParentFour',
    'InheritedMethodMiddlewareExcluded/src/ChildFour',
    'InheritRouteMiddleware/src/ParentOne',
    'InheritRouteMiddleware/src/ChildOne',
    'InheritRouteMiddleware/src/ParentTwo',
    'InheritRouteMiddleware/src/ChildTwo',
    'InheritRouteMiddleware/src/ParentThree',
    'InheritRouteMiddleware/src/ChildThree',
    'InheritRouteMiddleware/src/ParentFour',
    'InheritRouteMiddleware/src/ChildFour',
    'InheritRouteMiddleware/src/ParentFive',
    'InheritRouteMiddleware/src/ChildFive',
] as $fixture) {
    require_once __DIR__ . "/Fixtures/$fixture.php";
}

/**
 * Boots a fixture module with every parent registered as replaced by its child.
 *
 * @param array<class-string, class-string> $replacements parent => child
 * @param array<int, class-string> $globalMiddleware
 */
function inheritedMiddlewareRouter(
    string $module,
    array $replacements,
    array $globalMiddleware = [],
): Router {
    $registry = new PreferenceRegistry();

    foreach ($replacements as $parent => $child) {
        $registry->register($parent, $child);
    }

    return (new RoutingBootstrapper(
        modules: [new ModuleManifest(name: 'test/inherited', version: '1.0.0', path: __DIR__ . "/Fixtures/$module")],
        container: new Container($registry),
        preferenceRegistry: $registry,
        classFileParser: new ClassFileParser(),
    ))->boot($globalMiddleware);
}

function inheritedMiddlewareRequest(
    string $path,
): Request {
    return new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path]);
}

/**
 * @param class-string $controller
 * @return array<int, class-string>
 */
function inheritedRouteMiddleware(
    string $controller,
): array {
    return (new RouteDiscovery())->discoverFromClass($controller)[0]->middleware;
}

/**
 * Routes a controller resolves to, keyed by action name.
 *
 * @param class-string $controller
 * @param array<class-string, class-string> $replacements parent => child
 * @return array<string, RouteDefinition>
 */
function inheritRouteRoutes(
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

describe('method-level middleware on overriding actions', function (): void {
    beforeEach(function (): void {
        AbstractRecordingMiddleware::$ran = [];
    });

    $mainReplacements = [
        ParentOne::class => ChildOne::class,
        ParentTwo::class => ChildTwo::class,
        ParentThree::class => ChildThree::class,
        ParentFive::class => ChildFive::class,
        Grandparent::class => Middle::class,
        Middle::class => ChildSix::class,
        GrandparentSeven::class => MiddleSeven::class,
        MiddleSeven::class => ChildSeven::class,
    ];

    it(
        'runs the parent method middleware on an action a Preference overrides with its own route attribute',
        function () use ($mainReplacements): void {
            $router = inheritedMiddlewareRouter(
                'InheritedMethodMiddleware',
                $mainReplacements,
                [FirstGlobalMiddleware::class, SecondGlobalMiddleware::class],
            );

            $response = $router->handle(inheritedMiddlewareRequest('/inherit/x'));

            expect($response->body())->toBe('ok')
                ->and(AbstractRecordingMiddleware::$ran)->toBe([
                    'FirstGlobalMiddleware',
                    'SecondGlobalMiddleware',
                    'GuardMiddleware',
                ]);
        },
    );

    it(
        'runs middleware from the parent route attribute on an overriding action',
        function () use ($mainReplacements): void {
            $router = inheritedMiddlewareRouter(
                'InheritedMethodMiddleware',
                $mainReplacements,
                [FirstGlobalMiddleware::class, SecondGlobalMiddleware::class],
            );

            $response = $router->handle(inheritedMiddlewareRequest('/inherit/y'));

            expect($response->body())->toBe('ok')
                ->and(AbstractRecordingMiddleware::$ran)->toBe([
                    'FirstGlobalMiddleware',
                    'SecondGlobalMiddleware',
                    'GuardMiddleware',
                ]);
        },
    );

    it(
        'keeps the parent method WithoutMiddleware exclusion on an overriding action',
        function () use ($mainReplacements): void {
            $router = inheritedMiddlewareRouter(
                'InheritedMethodMiddleware',
                $mainReplacements,
                [FirstGlobalMiddleware::class, SecondGlobalMiddleware::class],
            );

            $router->handle(inheritedMiddlewareRequest('/inherit/z'));

            expect(AbstractRecordingMiddleware::$ran)->toBe(['SecondGlobalMiddleware']);
        },
    );

    it('lets an overriding action remove inherited method middleware with WithoutMiddleware', function (): void {
        $router = inheritedMiddlewareRouter(
            'InheritedMethodMiddlewareExcluded',
            [ParentFour::class => ChildFour::class],
        );

        $response = $router->handle(inheritedMiddlewareRequest('/inherit/w'));
        $route = (new RouteDiscovery())->discoverFromClass(ChildFour::class)[0];

        expect($response->body())->toBe('ok')
            ->and($response->headers())->not->toHaveKey('X-Ran')
            ->and($route->middleware)->toBe([GuardMiddleware::class]);
    });

    it('lists a parent middleware once when the override repeats it', function (): void {
        expect(inheritedRouteMiddleware(ChildFive::class))->toBe([
            GuardMiddleware::class,
            AuditMiddleware::class,
        ]);
    });

    it('collects method middleware across a three level controller hierarchy', function (): void {
        expect(inheritedRouteMiddleware(ChildSix::class))->toBe([
            GuardMiddleware::class,
            AuditMiddleware::class,
            RouteOnlyMiddleware::class,
        ]);
    });

    it(
        'keeps grandparent method middleware on an action a middle class overrides and the Preference inherits',
        function (): void {
            expect(inheritedRouteMiddleware(ChildSeven::class))->toBe([GuardMiddleware::class]);
        },
    );
});

describe('class-level middleware on InheritRoute overrides', function (): void {
    beforeEach(function (): void {
        AbstractRecordingMiddleware::$ran = [];
    });

    $inheritReplacements = [
        InheritParentOne::class => InheritChildOne::class,
        InheritParentTwo::class => InheritChildTwo::class,
        InheritParentThree::class => InheritChildThree::class,
        InheritParentFour::class => InheritChildFour::class,
        InheritParentFive::class => InheritChildFive::class,
    ];

    it(
        'applies child class middleware to inherited actions and InheritRoute overrides alike',
        function () use ($inheritReplacements): void {
            $routes = inheritRouteRoutes(InheritChildOne::class, $inheritReplacements);

            expect($routes['index']->middleware)->toBe([AuditMiddleware::class])
                ->and($routes['edit']->middleware)->toBe([AuditMiddleware::class]);
        },
    );

    it(
        'applies a child class WithoutMiddleware exclusion to inherited actions and InheritRoute overrides alike',
        function () use ($inheritReplacements): void {
            $router = inheritedMiddlewareRouter(
                'InheritRouteMiddleware',
                $inheritReplacements,
                [FirstGlobalMiddleware::class, SecondGlobalMiddleware::class],
            );

            $router->handle(inheritedMiddlewareRequest('/ir/two/index'));
            $indexRan = AbstractRecordingMiddleware::$ran;
            AbstractRecordingMiddleware::$ran = [];
            $router->handle(inheritedMiddlewareRequest('/ir/two/edit'));

            expect($indexRan)->toBe(['SecondGlobalMiddleware'])
                ->and(AbstractRecordingMiddleware::$ran)->toBe(['SecondGlobalMiddleware']);
        },
    );

    it(
        'applies WithoutMiddleware declared on an InheritRoute override',
        function () use ($inheritReplacements): void {
            $router = inheritedMiddlewareRouter(
                'InheritRouteMiddleware',
                $inheritReplacements,
                [FirstGlobalMiddleware::class, SecondGlobalMiddleware::class],
            );

            $response = $router->handle(inheritedMiddlewareRequest('/ir/three/edit'));

            expect($response->body())->toBe('ok')
                ->and(AbstractRecordingMiddleware::$ran)->toBe(['FirstGlobalMiddleware', 'SecondGlobalMiddleware']);
        },
    );

    it(
        'applies Middleware declared on an InheritRoute override',
        function () use ($inheritReplacements): void {
            $routes = inheritRouteRoutes(InheritChildFour::class, $inheritReplacements);

            expect($routes['edit']->middleware)->toBe([AuditMiddleware::class]);
        },
    );

    it(
        'orders InheritRoute middleware like a re-declared route',
        function () use ($inheritReplacements): void {
            $route = inheritRouteRoutes(InheritChildFive::class, $inheritReplacements)['edit'];

            expect($route->middleware)->toBe([
                GuardMiddleware::class,
                RouteOnlyMiddleware::class,
                AuditMiddleware::class,
                SecondGlobalMiddleware::class,
            ])->and($route->path)->toBe('/ir/five/edit');
        },
    );
});
