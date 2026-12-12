<?php

declare(strict_types=1);

namespace Marko\Authorization\Tests\Feature;

use DateTimeImmutable;
use Marko\Authentication\Contracts\GuardInterface;
use Marko\Authorization\Attributes\Can;
use Marko\Authorization\AuthorizableInterface;
use Marko\Authorization\Contracts\GateInterface;
use Marko\Authorization\Gate;
use Marko\Authorization\Middleware\AuthorizationMiddleware;
use Marko\Authorization\PolicyRegistry;
use Marko\Authorization\Tests\Support\GateHooks;
use Marko\Core\Attributes\Preference;
use Marko\Core\Container\Container;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\InheritRoute;
use Marko\Routing\Attributes\WithoutMiddleware;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\PreferenceRouteResolver;
use Marko\Routing\RouteCollection;
use Marko\Routing\RouteDiscovery;
use Marko\Routing\RouteMatcher;
use Marko\Routing\Router;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeGuard;

#[Can('admin.access')]
class CanPreferenceParentController
{
    /** @noinspection PhpUnused - Invoked via the router */
    #[Get('/can-preference/list')]
    public function list(): Response
    {
        return new Response(body: 'list');
    }

    /** @noinspection PhpUnused - Invoked via the router */
    #[Get('/can-preference/show')]
    public function show(): Response
    {
        return new Response(body: 'parent show');
    }

    /** @noinspection PhpUnused - Invoked via the router */
    #[Get('/can-preference/open')]
    public function open(): Response
    {
        return new Response(body: 'parent open');
    }
}

#[Preference(replaces: CanPreferenceParentController::class)]
class CanPreferenceChildController extends CanPreferenceParentController
{
    /** @noinspection PhpUnused - Invoked via the router */
    #[InheritRoute]
    public function show(): Response
    {
        return new Response(body: 'child show');
    }

    /** @noinspection PhpUnused - Invoked via the router */
    #[Get('/can-preference/open')]
    #[WithoutMiddleware(AuthorizationMiddleware::class)]
    public function open(): Response
    {
        return new Response(body: 'child open');
    }
}

class CanPreferenceStubUser implements AuthorizableInterface
{
    public function getAuthIdentifier(): int
    {
        return 1;
    }

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthPassword(): string
    {
        return 'hashed';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken(
        ?string $token,
    ): void {}

    public function getRememberTokenExpiresAt(): ?DateTimeImmutable
    {
        return null;
    }

    public function setRememberTokenExpiresAt(
        ?DateTimeImmutable $expiresAt,
    ): void {}

    public function getRememberTokenName(): string
    {
        return 'remember_token';
    }

    public function can(
        string $ability,
        mixed ...$arguments,
    ): bool {
        return false;
    }
}

function createCanPreferenceContainer(
    bool $allowed,
    bool $authenticated,
): Container {
    $guard = new FakeGuard(name: 'web', attemptResult: false);

    if ($authenticated) {
        $guard->setUser(new CanPreferenceStubUser());
    }

    $gate = new Gate(
        guard: fn (): GuardInterface => $guard,
        policyRegistry: new PolicyRegistry(),
        gateHookRegistry: GateHooks::registry(),
        eventDispatcher: new FakeEventDispatcher(),
    );
    $gate->define('admin.access', fn (?AuthorizableInterface $user): bool => $allowed);

    $container = new Container();
    $container->bind(
        AuthorizationMiddleware::class,
        fn (): AuthorizationMiddleware => new AuthorizationMiddleware(
            gate: fn (): GateInterface => $gate,
            guard: fn (): GuardInterface => $guard,
        ),
    );

    return $container;
}

function createCanPreferenceRequest(
    string $path,
): Request {
    return new Request(server: [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => $path,
    ]);
}

/**
 * Resolve the routes of a real #[Preference] subclass and build a Router with
 * AuthorizationMiddleware in the global stack.
 */
function createCanPreferenceRouter(
    bool $allowed = true,
    bool $authenticated = true,
): Router {
    $registry = new PreferenceRegistry();
    $registry->register(CanPreferenceParentController::class, CanPreferenceChildController::class);

    $routes = new RouteCollection();
    $resolver = new PreferenceRouteResolver($registry, new RouteDiscovery());

    foreach ($resolver->resolveRoutes(CanPreferenceChildController::class) as $route) {
        $routes->add($route);
    }

    return new Router(
        matcher: new RouteMatcher($routes),
        container: createCanPreferenceContainer($allowed, $authenticated),
        globalMiddleware: [AuthorizationMiddleware::class],
    );
}

it('rejects a guest on a Preference subclass of a controller with class-level Can', function (): void {
    $router = createCanPreferenceRouter(authenticated: false);

    $response = $router->handle(createCanPreferenceRequest('/can-preference/list'));

    expect($response->statusCode())->toBe(401)
        ->and($response->body())->not->toBe('list');
});

it('rejects a guest on an action a Preference subclass overrides with InheritRoute and no Can', function (): void {
    $router = createCanPreferenceRouter(authenticated: false);

    $response = $router->handle(createCanPreferenceRequest('/can-preference/show'));

    expect($response->statusCode())->toBe(401)
        ->and($response->body())->not->toBe('child show');
});

it('denies an authenticated user without the ability on a Preference subclass route', function (): void {
    $router = createCanPreferenceRouter(allowed: false);

    $response = $router->handle(createCanPreferenceRequest('/can-preference/list'));

    expect($response->statusCode())->toBe(403);
});

it(
    'lets a guest through only where the Preference subclass re-declares the route without AuthorizationMiddleware',
    function (): void {
        $router = createCanPreferenceRouter(authenticated: false);

        $inherited = $router->handle(createCanPreferenceRequest('/can-preference/list'));
        $reDeclared = $router->handle(createCanPreferenceRequest('/can-preference/open'));

        expect($inherited->statusCode())->toBe(401)
            ->and($reDeclared->statusCode())->toBe(200)
            ->and($reDeclared->body())->toBe('child open');
    },
);
