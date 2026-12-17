<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Unit\Attributes\CurrentUser;

use Countable;
use Marko\Authentication\Attributes\CurrentUser;
use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\AuthManager;
use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Authentication\Tests\Fixtures\BoundProviderResolver;
use Marko\Authentication\Tests\Fixtures\StatelessFakeGuard;
use Marko\Authentication\Token\RememberTokenManager;
use Marko\Core\Container\Container;
use Marko\Routing\Exceptions\RouteException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\RouteCollection;
use Marko\Routing\RouteDefinition;
use Marko\Routing\RouteMatcher;
use Marko\Routing\Router;
use Marko\Testing\Fake\FakeAuthenticatable;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeCookieJar;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeGuard;
use Marko\Testing\Fake\FakeSession;
use Marko\Testing\Fake\FakeUserProvider;
use ReflectionParameter;
use Throwable;

class AppUser extends FakeAuthenticatable {}

class StaffUser extends FakeAuthenticatable {}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class DefaultGuardController
{
    public mixed $received = 'not called';

    public function action(
        #[CurrentUser] AppUser $user,
    ): Response {
        $this->received = $user;

        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class NamedGuardController
{
    public mixed $received = 'not called';

    public function action(
        #[CurrentUser(guard: 'api')] AppUser $user,
    ): Response {
        $this->received = $user;

        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class NullableController
{
    public mixed $received = 'not called';

    public function action(
        #[CurrentUser] ?AppUser $user,
    ): Response {
        $this->received = $user;

        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class DefaultValueController
{
    public mixed $received = 'not called';

    public function action(
        #[CurrentUser] ?AppUser $user = new AppUser(99),
    ): Response {
        $this->received = $user;

        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class UntypedController
{
    public function action(
        #[CurrentUser] $user,
    ): Response {
        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BuiltinTypeController
{
    public function action(
        #[CurrentUser] string $user,
    ): Response {
        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class UnionTypeController
{
    public function action(
        #[CurrentUser] AppUser|StaffUser $user,
    ): Response {
        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class IntersectionTypeController
{
    public function action(
        #[CurrentUser] AuthenticatableInterface&Countable $user,
    ): Response {
        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class MissingClassController
{
    public function action(
        #[CurrentUser] MissingUser $user,
    ): Response {
        return new Response('OK');
    }
}

/**
 * Run `$run` and return what it throws, or null.
 */
function thrownBy(
    callable $run,
): ?Throwable {
    try {
        $run();
    } catch (Throwable $throwable) {
        return $throwable;
    }

    return null;
}

/**
 * An AuthManager whose guards `web` (the default) and `api` are the given fakes.
 */
function authManagerWith(
    FakeGuard $web,
    ?FakeGuard $api = null,
): AuthManager {
    $manager = new AuthManager(
        config: new AuthConfig(new FakeConfigRepository([
            'authentication.default.guard' => 'web',
            'authentication.guards' => [
                'web' => ['driver' => 'session', 'provider' => 'users'],
                'api' => ['driver' => 'token', 'provider' => 'users'],
            ],
        ])),
        session: new FakeSession(),
        providerResolver: BoundProviderResolver::for(new FakeUserProvider()),
        eventDispatcher: new FakeEventDispatcher(),
        cookieJar: new FakeCookieJar(),
        rememberTokenManager: new RememberTokenManager(new FakeClock()),
        objectFactory: new Container(),
        guardDriverRegistry: StatelessFakeGuard::tokenDriverRegistry(),
    );
    $manager->useGuard('web', $web);

    if ($api !== null) {
        $manager->useGuard('api', $api);
    }

    return $manager;
}

/**
 * Dispatch GET /account to `$controller->action()` through a real Router.
 */
function dispatchCurrentUser(
    object $controller,
    AuthManager $manager,
): Response {
    $routes = new RouteCollection();
    $routes->add(new RouteDefinition(
        method: 'GET',
        path: '/account',
        controller: $controller::class,
        action: 'action',
    ));

    $container = new Container();
    $container->instance($controller::class, $controller);
    $container->instance(AuthManager::class, $manager);

    return new Router(matcher: new RouteMatcher($routes), container: $container)->handle(new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/account', 'HTTP_ACCEPT' => 'application/json'],
    ));
}

describe('#[CurrentUser]', function (): void {
    it('gives the action the user of the default guard', function (): void {
        $user = new AppUser();
        $web = new FakeGuard('web');
        $web->setUser($user);
        $controller = new DefaultGuardController();

        $response = dispatchCurrentUser($controller, authManagerWith($web));

        expect($response->statusCode())->toBe(200)
            ->and($controller->received)->toBe($user);
    });

    it('reads the user from the named guard', function (): void {
        $webUser = new AppUser();
        $apiUser = new AppUser(2);
        $web = new FakeGuard('web');
        $web->setUser($webUser);
        $api = new FakeGuard('api');
        $api->setUser($apiUser);
        $controller = new NamedGuardController();

        dispatchCurrentUser($controller, authManagerWith($web, $api));

        expect($controller->received)->toBe($apiUser);
    });

    it('names AuthMiddleware when a required user is missing', function (): void {
        $controller = new DefaultGuardController();

        $exception = thrownBy(fn () => dispatchCurrentUser($controller, authManagerWith(new FakeGuard('web'))));

        expect($exception)->toBeInstanceOf(AuthException::class)
            ->and($exception->getMessage())->toContain("'web'", DefaultGuardController::class, 'action()', "'user'")
            ->and($exception->getSuggestion())->toContain('AuthMiddleware', 'nullable')
            ->and($controller->received)->toBe('not called');
    });

    it('gives null to a nullable param for a guest', function (): void {
        $controller = new NullableController();

        $response = dispatchCurrentUser($controller, authManagerWith(new FakeGuard('web')));

        expect($response->statusCode())->toBe(200)
            ->and($controller->received)->toBeNull();
    });

    it('keeps the default of a param for a guest', function (): void {
        $controller = new DefaultValueController();

        dispatchCurrentUser($controller, authManagerWith(new FakeGuard('web')));

        expect($controller->received)->toBeInstanceOf(AppUser::class)
            ->and($controller->received->getAuthIdentifier())->toBe(99);
    });

    it('names both classes when the user is of another class', function (
        object $controller,
    ): void {
        $web = new FakeGuard('web');
        $web->setUser(new StaffUser());

        $exception = thrownBy(fn () => dispatchCurrentUser($controller, authManagerWith($web)));

        expect($exception)->toBeInstanceOf(AuthException::class)
            ->and($exception->getMessage())->toContain(AppUser::class, StaffUser::class, "'web'")
            ->and($exception->getSuggestion())->toContain(AppUser::class, 'guard:');
    })->with([
        'a required param' => [new DefaultGuardController()],
        'a nullable param' => [new NullableController()],
    ]);

    it('rejects a param without a single class type', function (
        string $controller,
        string $reason,
    ): void {
        $parameter = new ReflectionParameter([$controller, 'action'], 0);
        $route = new RouteDefinition(method: 'GET', path: '/account', controller: $controller, action: 'action');

        foreach ([
            'validate' => fn () => new CurrentUser()->validate($parameter, $route),
            'dispatch' => fn () => dispatchCurrentUser(new $controller(), authManagerWith(new FakeGuard('web'))),
        ] as $name => $run) {
            $exception = thrownBy($run);

            expect($exception)->toBeInstanceOf(RouteException::class)
                ->and($exception->getMessage())->toContain('#[' . CurrentUser::class . ']', "'user'", $reason)
                ->and($exception->getContext())->toContain(
                    $name === 'validate' ? 'GET /account' : "$controller::action()",
                );
        }
    })->with([
        'no type' => [UntypedController::class, 'has no type'],
        'a builtin type' => [BuiltinTypeController::class, "'string'"],
        'a union type' => [UnionTypeController::class, 'union or intersection'],
        'an intersection type' => [IntersectionTypeController::class, 'union or intersection'],
        'a class that does not exist' => [MissingClassController::class, MissingUser::class],
    ]);
});
