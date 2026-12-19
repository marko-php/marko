<?php

declare(strict_types=1);

use Marko\Routing\Exceptions\RouteException;
use Marko\Routing\RouteDefinition;
use Marko\Routing\RouteDiscovery;
use Test\DiscoveryModule\DeleteController;
use Test\DiscoveryModule\DisabledRouteController;
use Test\DiscoveryModule\GetController;
use Test\DiscoveryModule\HeadOptionsController;
use Test\DiscoveryModule\InlineMiddlewareController;
use Test\DiscoveryModule\MiddlewareController;
use Test\DiscoveryModule\MissingAttributeController;
use Test\DiscoveryModule\MultiRouteController;
use Test\DiscoveryModule\PatchController;
use Test\DiscoveryModule\PostController;
use Test\DiscoveryModule\PutController;

beforeEach(function () {
    $this->discovery = new RouteDiscovery();
    $this->fixturesPath = __DIR__ . '/Fixtures/DiscoveryModule';
});

it('offers no module-level discovery that would always find nothing', function () {
    expect(method_exists(RouteDiscovery::class, 'discoverInModule'))->toBeFalse();
});

it('finds methods with Get attribute', function () {
    require_once $this->fixturesPath . '/src/GetController.php';

    $routes = $this->discovery->discoverFromClass(GetController::class);

    expect($routes)->toHaveCount(1)
        ->and($routes[0])->toBeInstanceOf(RouteDefinition::class)
        ->and($routes[0]->method)->toBe('GET');
});

it('finds methods with Post attribute', function () {
    require_once $this->fixturesPath . '/src/PostController.php';

    $routes = $this->discovery->discoverFromClass(PostController::class);

    expect($routes)->toHaveCount(1)
        ->and($routes[0])->toBeInstanceOf(RouteDefinition::class)
        ->and($routes[0]->method)->toBe('POST');
});

it('finds methods with Put attribute', function () {
    require_once $this->fixturesPath . '/src/PutController.php';

    $routes = $this->discovery->discoverFromClass(PutController::class);

    expect($routes)->toHaveCount(1)
        ->and($routes[0])->toBeInstanceOf(RouteDefinition::class)
        ->and($routes[0]->method)->toBe('PUT');
});

it('finds methods with Patch attribute', function () {
    require_once $this->fixturesPath . '/src/PatchController.php';

    $routes = $this->discovery->discoverFromClass(PatchController::class);

    expect($routes)->toHaveCount(1)
        ->and($routes[0])->toBeInstanceOf(RouteDefinition::class)
        ->and($routes[0]->method)->toBe('PATCH');
});

it('finds methods with Delete attribute', function () {
    require_once $this->fixturesPath . '/src/DeleteController.php';

    $routes = $this->discovery->discoverFromClass(DeleteController::class);

    expect($routes)->toHaveCount(1)
        ->and($routes[0])->toBeInstanceOf(RouteDefinition::class)
        ->and($routes[0]->method)->toBe('DELETE');
});

it('discovers Head and Options routes on controller methods', function () {
    require_once $this->fixturesPath . '/src/HeadOptionsController.php';

    $routes = $this->discovery->discoverFromClass(HeadOptionsController::class);

    expect(array_map(fn (RouteDefinition $route): string => $route->method, $routes))->toBe(['HEAD', 'OPTIONS']);
});

it('creates RouteDefinition for each discovered route', function () {
    require_once $this->fixturesPath . '/src/GetController.php';

    $routes = $this->discovery->discoverFromClass(GetController::class);

    expect($routes[0])->toBeInstanceOf(RouteDefinition::class);
});

it('extracts path from route attribute', function () {
    require_once $this->fixturesPath . '/src/GetController.php';

    $routes = $this->discovery->discoverFromClass(GetController::class);

    expect($routes[0]->path)->toBe('/posts');
});

it('extracts controller class name', function () {
    require_once $this->fixturesPath . '/src/GetController.php';

    $routes = $this->discovery->discoverFromClass(GetController::class);

    expect($routes[0]->controller)->toBe(GetController::class);
});

it('extracts method name', function () {
    require_once $this->fixturesPath . '/src/GetController.php';

    $routes = $this->discovery->discoverFromClass(GetController::class);

    expect($routes[0]->action)->toBe('index');
});

it('combines class-level middleware with method-level middleware', function () {
    require_once $this->fixturesPath . '/src/MiddlewareController.php';

    $routes = $this->discovery->discoverFromClass(MiddlewareController::class);

    $withMiddlewareRoute = array_first(array_filter(
        $routes,
        fn ($r) => $r->action === 'withMiddleware',
    ));

    expect($withMiddlewareRoute->middleware)->toContain('ClassMiddleware')
        ->and($withMiddlewareRoute->middleware)->toContain('MethodMiddleware');
});

it('applies class middleware before method middleware', function () {
    require_once $this->fixturesPath . '/src/MiddlewareController.php';

    $routes = $this->discovery->discoverFromClass(MiddlewareController::class);

    $withMiddlewareRoute = array_first(array_filter(
        $routes,
        fn ($r) => $r->action === 'withMiddleware',
    ));

    expect($withMiddlewareRoute->middleware)->toBe(['ClassMiddleware', 'MethodMiddleware']);
});

it('skips methods with DisableRoute attribute', function () {
    require_once $this->fixturesPath . '/src/DisabledRouteController.php';

    $routes = $this->discovery->discoverFromClass(DisabledRouteController::class);

    $actions = array_map(fn ($r) => $r->action, $routes);

    expect($routes)->toHaveCount(1)
        ->and($actions)->toContain('enabled')
        ->and($actions)->not->toContain('disabled');
});

it('handles multiple routes in same controller', function () {
    require_once $this->fixturesPath . '/src/MultiRouteController.php';

    $routes = $this->discovery->discoverFromClass(MultiRouteController::class);

    expect($routes)->toHaveCount(5);

    $methods = array_map(fn ($r) => $r->method, $routes);

    expect($methods)->toContain('GET')
        ->and($methods)->toContain('POST')
        ->and($methods)->toContain('PUT')
        ->and($methods)->toContain('DELETE');
});

it('includes middleware from route attribute inline parameter', function () {
    require_once $this->fixturesPath . '/src/InlineMiddlewareController.php';

    $routes = $this->discovery->discoverFromClass(InlineMiddlewareController::class);

    $inlineRoute = array_first(array_filter(
        $routes,
        fn ($r) => $r->action === 'inlineOnly',
    ));

    expect($inlineRoute->middleware)->toContain('ClassMiddleware')
        ->and($inlineRoute->middleware)->toContain('InlineMiddleware');
});

it('orders class middleware before inline before method middleware', function () {
    require_once $this->fixturesPath . '/src/InlineMiddlewareController.php';

    $routes = $this->discovery->discoverFromClass(InlineMiddlewareController::class);

    $combinedRoute = array_first(array_filter(
        $routes,
        fn ($r) => $r->action === 'combinedAll',
    ));

    expect($combinedRoute->middleware)->toBe(['ClassMiddleware', 'InlineMiddleware', 'MethodMiddleware']);
});

it('throws for a missing Marko attribute class next to a route attribute', function () {
    require_once $this->fixturesPath . '/src/MissingAttributeController.php';

    try {
        $this->discovery->discoverFromClass(MissingAttributeController::class);
        $exception = null;
    } catch (RouteException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(RouteException::class)
        ->and($exception?->getMessage())
        ->toBe(
            "Attribute class 'Marko\\NonExistentPackage\\Attributes\\SomeAttribute' not found on controller '" . MissingAttributeController::class . "'",
        )
        ->and($exception?->getSuggestion())->toContain('remove the attribute if it is not wanted');
});
