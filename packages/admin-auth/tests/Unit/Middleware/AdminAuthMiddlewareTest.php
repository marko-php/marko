<?php

declare(strict_types=1);

namespace Marko\AdminAuth\Tests\Unit\Middleware;

use DateTimeImmutable;
use Marko\Admin\Config\AdminConfigInterface;
use Marko\AdminAuth\AdminGuardResolver;
use Marko\AdminAuth\Attributes\RequiresPermission;
use Marko\AdminAuth\Config\AdminAuthConfig;
use Marko\AdminAuth\Contracts\PermissionRegistryInterface;
use Marko\AdminAuth\Entity\AdminUser;
use Marko\AdminAuth\Entity\Role;
use Marko\AdminAuth\Http\AdminIntendedUrl;
use Marko\AdminAuth\Middleware\AdminAuthMiddleware;
use Marko\AdminAuth\PermissionRegistry;
use Marko\AdminAuth\Tests\Fixtures\FixedAdminGuardResolver;
use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\AuthManager;
use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Contracts\GuardInterface;
use Marko\Authentication\Contracts\StatelessGuardInterface;
use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\Authentication\Exceptions\UnauthenticatedException;
use Marko\Authentication\Token\RememberTokenManager;
use Marko\Authentication\UserProviderResolver;
use Marko\Core\Container\Container;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Testing\Fake\FakeAuthenticatable;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeCookieJar;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeGuard;
use Marko\Testing\Fake\FakeSession;
use Marko\Testing\Fake\FakeUserProvider;
use RuntimeException;

// Test controller classes for attribute reflection
class TestControllerWithPermission
{
    #[RequiresPermission('posts.create')]
    public function create(): Response
    {
        return new Response(body: 'created', statusCode: 200);
    }
}

class TestControllerWithoutPermission
{
    public function index(): Response
    {
        return new Response(body: 'index', statusCode: 200);
    }
}

class TestControllerWithWildcardPermission
{
    #[RequiresPermission('posts.delete')]
    public function delete(): Response
    {
        return new Response(body: 'deleted', statusCode: 200);
    }
}

#[RequiresPermission('settings.manage')]
class TestControllerWithClassPermission
{
    public function index(): Response
    {
        return new Response(body: 'index', statusCode: 200);
    }

    #[RequiresPermission('settings.view')]
    public function show(): Response
    {
        return new Response(body: 'show', statusCode: 200);
    }
}

#[RequiresPermission('inherit.class')]
class InheritanceClassPermissionParent
{
    public function index(): Response
    {
        return new Response(body: 'index');
    }
}

class InheritanceClassPermissionChild extends InheritanceClassPermissionParent {}

class InheritanceMethodPermissionParent
{
    #[RequiresPermission('inherit.method')]
    public function edit(): Response
    {
        return new Response(body: 'edit');
    }
}

class InheritanceMethodPermissionChild extends InheritanceMethodPermissionParent
{
    public function edit(): Response
    {
        return new Response(body: 'child edit');
    }
}

class InheritanceTightenedPermissionParent
{
    #[RequiresPermission('inherit.parent-index')]
    public function index(): Response
    {
        return new Response(body: 'index');
    }

    #[RequiresPermission('inherit.parent-show')]
    public function show(): Response
    {
        return new Response(body: 'show');
    }
}

class InheritanceTightenedPermissionChild extends InheritanceTightenedPermissionParent
{
    #[RequiresPermission('inherit.child-index')]
    public function index(): Response
    {
        return new Response(body: 'child index');
    }
}

// Simple stub for AdminConfigInterface
readonly class StubAdminConfig implements AdminConfigInterface
{
    public function __construct(
        private string $routePrefix = '/admin',
        private string $name = 'Admin',
    ) {}

    public function getRoutePrefix(): string
    {
        return $this->routePrefix;
    }

    public function getName(): string
    {
        return $this->name;
    }
}

// Stands in for a token guard: stateless, with a Bearer challenge
class StatelessAdminGuard extends FakeGuard implements StatelessGuardInterface
{
    public function getChallenge(): string
    {
        return 'Bearer';
    }
}

// Stands in for AdminUserProvider: the admin guard's own user store
class MiddlewareAdminProvider extends FakeUserProvider {}

// Helper to create a standard middleware instance
function createMiddleware(
    ?GuardInterface $guard = null,
    ?AdminConfigInterface $adminConfig = null,
    ?PermissionRegistryInterface $permissionRegistry = null,
    ?AdminIntendedUrl $intendedUrl = null,
): AdminAuthMiddleware {
    return new AdminAuthMiddleware(
        adminGuard: new FixedAdminGuardResolver($guard ?? new FakeGuard(name: 'admin', attemptResult: false)),
        adminConfig: $adminConfig ?? new StubAdminConfig(),
        permissionRegistry: $permissionRegistry ?? new PermissionRegistry(),
        intendedUrl: $intendedUrl,
    );
}

function createAdminUser(
    ?array $roles = null,
    array $permissionKeys = [],
): AdminUser {
    $user = new AdminUser();
    $user->id = 1;
    $user->email = 'admin@example.com';
    $user->password = 'hashed';
    $user->name = 'Admin User';

    if ($roles !== null) {
        $user->setRoles(roles: $roles, permissionKeys: $permissionKeys);
    }

    return $user;
}

function createSuccessNext(): callable
{
    return fn (Request $r): Response => new Response(body: 'success', statusCode: 200);
}

function captureHttpException(
    AdminAuthMiddleware $middleware,
    Request $request,
): HttpException {
    try {
        $middleware->handle($request, createSuccessNext());
    } catch (HttpException $exception) {
        return $exception;
    }

    throw new RuntimeException('Expected AdminAuthMiddleware to throw an HttpException.');
}

it('throws a 401 HttpException for an unauthenticated request that wants JSON', function (): void {
    $guard = new FakeGuard(name: 'admin', attemptResult: false); // No user set
    $middleware = createMiddleware(guard: $guard);

    $request = (new Request(server: ['HTTP_ACCEPT' => 'application/json']))
        ->withRoute(TestControllerWithPermission::class, 'create');

    $exception = captureHttpException($middleware, $request);

    expect($exception->getStatusCode())->toBe(401)
        ->and($exception->getMessage())->toBe('Unauthorized.');
});

it('throws an UnauthenticatedException for an unauthenticated JSON request', function (): void {
    $request = (new Request(server: ['HTTP_ACCEPT' => 'application/json']))
        ->withRoute(TestControllerWithoutPermission::class, 'index');

    $exception = captureHttpException(createMiddleware(), $request);

    expect($exception)->toBeInstanceOf(UnauthenticatedException::class)
        ->and($exception->getHeaders())->toBe([]);
});

it("adds the guard's WWW-Authenticate challenge to the JSON 401 when the admin guard is stateless", function (): void {
    $middleware = createMiddleware(guard: new StatelessAdminGuard(name: 'admin-api', attemptResult: false));

    $request = (new Request(server: ['HTTP_ACCEPT' => 'application/json']))
        ->withRoute(TestControllerWithoutPermission::class, 'index');

    $exception = captureHttpException($middleware, $request);

    expect($exception->getStatusCode())->toBe(401)
        ->and($exception->getHeaders())->toBe(['WWW-Authenticate' => 'Bearer']);
});

it('passes through when user is authenticated and no RequiresPermission attribute present', function (): void {
    $guard = new FakeGuard(name: 'admin', attemptResult: false);
    $user = createAdminUser();
    $guard->setUser($user);

    $middleware = createMiddleware(guard: $guard);

    $request = (new Request())->withRoute(TestControllerWithoutPermission::class, 'index');

    $response = $middleware->handle($request, createSuccessNext());

    expect($response->statusCode())->toBe(200)
        ->and($response->body())->toBe('success');
});

it('passes through when user has the required permission', function (): void {
    $guard = new FakeGuard(name: 'admin', attemptResult: false);
    $editorRole = new Role();
    $editorRole->id = 1;
    $editorRole->name = 'Editor';
    $editorRole->slug = 'editor';

    $user = createAdminUser(
        roles: [$editorRole],
        permissionKeys: ['posts.create', 'posts.edit'],
    );
    $guard->setUser($user);

    $middleware = createMiddleware(guard: $guard);

    $request = (new Request())->withRoute(TestControllerWithPermission::class, 'create');

    $response = $middleware->handle($request, createSuccessNext());

    expect($response->statusCode())->toBe(200)
        ->and($response->body())->toBe('success');
});

it('throws a 403 HttpException when the user lacks the required permission', function (): void {
    $guard = new FakeGuard(name: 'admin', attemptResult: false);
    $editorRole = new Role();
    $editorRole->id = 1;
    $editorRole->name = 'Editor';
    $editorRole->slug = 'editor';

    // User has posts.edit but NOT posts.create
    $user = createAdminUser(
        roles: [$editorRole],
        permissionKeys: ['posts.edit'],
    );
    $guard->setUser($user);

    $middleware = createMiddleware(guard: $guard);

    $request = (new Request())->withRoute(TestControllerWithPermission::class, 'create');

    $exception = captureHttpException($middleware, $request);

    expect($exception->getStatusCode())->toBe(403)
        ->and($exception->getMessage())->toBe('Forbidden.');
});

it('passes through for super admin users regardless of permission', function (): void {
    $guard = new FakeGuard(name: 'admin', attemptResult: false);
    $superAdminRole = new Role();
    $superAdminRole->id = 1;
    $superAdminRole->name = 'Super Admin';
    $superAdminRole->slug = 'super-admin';
    $superAdminRole->isSuperAdmin = '1';

    // Super admin has NO explicit permission keys, but should still pass
    $user = createAdminUser(
        roles: [$superAdminRole],
    );
    $guard->setUser($user);

    $middleware = createMiddleware(guard: $guard);

    $request = (new Request())->withRoute(TestControllerWithPermission::class, 'create');

    $response = $middleware->handle($request, createSuccessNext());

    expect($response->statusCode())->toBe(200)
        ->and($response->body())->toBe('success');
});

it('redirects an unauthenticated browser request to the admin login', function (): void {
    $guard = new FakeGuard(name: 'admin', attemptResult: false); // No user
    $adminConfig = new StubAdminConfig(routePrefix: '/admin');

    $middleware = createMiddleware(
        guard: $guard,
        adminConfig: $adminConfig,
    );

    // Web request: no Accept: application/json header
    $request = (new Request(server: [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/admin/posts/create',
    ]))->withRoute(TestControllerWithPermission::class, 'create');

    $response = $middleware->handle($request, createSuccessNext());

    expect($response->statusCode())->toBe(302)
        ->and($response->headers())->toHaveKey('Location')
        ->and($response->headers()['Location'])->toBe('/admin/login');
});

it(
    'throws a 401 instead of redirecting an unauthenticated browser request when the admin guard is stateless',
    function (): void {
        $middleware = createMiddleware(guard: new StatelessAdminGuard(name: 'admin-api', attemptResult: false));

        $request = (new Request(server: [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/admin/api/v1/me',
            'HTTP_ACCEPT' => 'text/html,application/xhtml+xml',
        ]))->withRoute(TestControllerWithoutPermission::class, 'index');

        $exception = captureHttpException($middleware, $request);

        expect($exception)->toBeInstanceOf(UnauthenticatedException::class)
            ->and($exception->getStatusCode())->toBe(401);
    },
);

it(
    "adds the guard's WWW-Authenticate challenge to the browser 401 when the admin guard is stateless",
    function (): void {
        $middleware = createMiddleware(guard: new StatelessAdminGuard(name: 'admin-api', attemptResult: false));

        $request = (new Request(server: [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/admin/api/v1/me',
            'HTTP_ACCEPT' => 'text/html,application/xhtml+xml',
        ]))->withRoute(TestControllerWithoutPermission::class, 'index');

        $exception = captureHttpException($middleware, $request);

        expect($exception->getHeaders())->toBe(['WWW-Authenticate' => 'Bearer']);
    },
);

it(
    'throws a 401 for an unauthenticated request with no Accept header when the admin guard is stateless',
    function (): void {
        $middleware = createMiddleware(guard: new StatelessAdminGuard(name: 'admin-api', attemptResult: false));

        // A bare curl/fetch call: no Accept header at all
        $request = (new Request(server: [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/admin/api/v1/sections',
        ]))->withRoute(TestControllerWithPermission::class, 'create');

        $exception = captureHttpException($middleware, $request);

        expect($exception)->toBeInstanceOf(UnauthenticatedException::class)
            ->and($exception->getStatusCode())->toBe(401)
            ->and($exception->getHeaders())->toBe(['WWW-Authenticate' => 'Bearer']);
    },
);

it(
    'throws a 401 for an unauthenticated JSON body without an Accept header on a stateful guard',
    function (): void {
        $middleware = createMiddleware(guard: new FakeGuard(name: 'admin', attemptResult: false));

        $request = (new Request(server: [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/admin/api/posts',
            'CONTENT_TYPE' => 'application/json',
        ]))->withRoute(TestControllerWithPermission::class, 'create');

        $exception = captureHttpException($middleware, $request);

        expect($exception->getStatusCode())->toBe(401);
    },
);

it('throws a 401 HttpException for an unauthenticated request asking for a +json type', function (): void {
    $guard = new FakeGuard(name: 'admin', attemptResult: false); // No user

    $middleware = createMiddleware(guard: $guard);

    $request = (new Request(server: [
        'REQUEST_METHOD' => 'POST',
        'REQUEST_URI' => '/admin/api/posts',
        'HTTP_ACCEPT' => 'application/vnd.api+json',
    ]))->withRoute(TestControllerWithPermission::class, 'create');

    $exception = captureHttpException($middleware, $request);

    expect($exception->getStatusCode())->toBe(401);
});

it('keeps the required permission key out of the 403 message and puts it in the context', function (): void {
    $guard = new FakeGuard(name: 'admin', attemptResult: false);
    $viewerRole = new Role();
    $viewerRole->id = 1;
    $viewerRole->name = 'Viewer';
    $viewerRole->slug = 'viewer';

    // User has posts.view but NOT posts.create
    $user = createAdminUser(
        roles: [$viewerRole],
        permissionKeys: ['posts.view'],
    );
    $guard->setUser($user);

    $middleware = createMiddleware(guard: $guard);

    // API request
    $request = (new Request(server: [
        'REQUEST_METHOD' => 'POST',
        'REQUEST_URI' => '/admin/api/posts',
        'HTTP_ACCEPT' => 'application/json',
    ]))->withRoute(TestControllerWithPermission::class, 'create');

    $exception = captureHttpException($middleware, $request);

    expect($exception->getStatusCode())->toBe(403)
        ->and($exception->getMessage())->not->toContain('posts.create')
        ->and($exception->getResponseData())->toBe(['message' => 'Forbidden.'])
        ->and($exception->getContext())->toContain('posts.create');
});

it('supports wildcard permission matching via user roles', function (): void {
    $guard = new FakeGuard(name: 'admin', attemptResult: false);
    $managerRole = new Role();
    $managerRole->id = 1;
    $managerRole->name = 'Posts Manager';
    $managerRole->slug = 'posts-manager';

    // User has wildcard 'posts.*' permission, controller requires 'posts.delete'
    $user = createAdminUser(
        roles: [$managerRole],
        permissionKeys: ['posts.*'],
    );
    $guard->setUser($user);

    $middleware = createMiddleware(guard: $guard);

    $request = (new Request())->withRoute(TestControllerWithWildcardPermission::class, 'delete');

    $response = $middleware->handle($request, createSuccessNext());

    expect($response->statusCode())->toBe(200)
        ->and($response->body())->toBe('success');
});

it('allows an authenticated admin through a route with no RequiresPermission attribute', function (): void {
    $guard = new FakeGuard(name: 'admin', attemptResult: false);
    $user = createAdminUser();
    $guard->setUser($user);

    $middleware = createMiddleware(guard: $guard);

    $request = (new Request())->withRoute(TestControllerWithoutPermission::class, 'index');

    $response = $middleware->handle($request, createSuccessNext());

    expect($response->statusCode())->toBe(200)
        ->and($response->body())->toBe('success');
});

it('denies a low-privilege admin with a 403 on a RequiresPermission route they lack', function (): void {
    $guard = new FakeGuard(name: 'admin', attemptResult: false);
    $viewerRole = new Role();
    $viewerRole->id = 1;
    $viewerRole->name = 'Viewer';
    $viewerRole->slug = 'viewer';

    $user = createAdminUser(roles: [$viewerRole], permissionKeys: ['posts.view']);
    $guard->setUser($user);

    $middleware = createMiddleware(guard: $guard);

    $request = (new Request())->withRoute(TestControllerWithPermission::class, 'create');

    expect(captureHttpException($middleware, $request)->getStatusCode())->toBe(403);
});

it('allows a properly-permissioned admin on a RequiresPermission route', function (): void {
    $guard = new FakeGuard(name: 'admin', attemptResult: false);
    $editorRole = new Role();
    $editorRole->id = 1;
    $editorRole->name = 'Editor';
    $editorRole->slug = 'editor';

    $user = createAdminUser(roles: [$editorRole], permissionKeys: ['posts.create', 'posts.edit']);
    $guard->setUser($user);

    $middleware = createMiddleware(guard: $guard);

    $request = (new Request())->withRoute(TestControllerWithPermission::class, 'create');

    $response = $middleware->handle($request, createSuccessNext());

    expect($response->statusCode())->toBe(200)
        ->and($response->body())->toBe('success');
});

it('reads the required permission from the route controller and action on the request', function (): void {
    $guard = new FakeGuard(name: 'admin', attemptResult: false);
    $viewerRole = new Role();
    $viewerRole->id = 1;
    $viewerRole->name = 'Viewer';
    $viewerRole->slug = 'viewer';

    // User has no posts.create permission
    $user = createAdminUser(roles: [$viewerRole], permissionKeys: ['posts.view']);
    $guard->setUser($user);

    $middleware = createMiddleware(guard: $guard);

    // Route context attached via withRoute — NOT via constructor params
    $request = (new Request())->withRoute(TestControllerWithPermission::class, 'create');

    // Permission must have been read from the request's route context
    expect(captureHttpException($middleware, $request)->getStatusCode())->toBe(403);
});

it('requires no permission when the request carries no route context (controller/action null)', function (): void {
    $guard = new FakeGuard(name: 'admin', attemptResult: false);
    $user = createAdminUser();
    $guard->setUser($user);

    $middleware = createMiddleware(guard: $guard);

    // No withRoute() — request has no route context
    $request = new Request();

    $response = $middleware->handle($request, createSuccessNext());

    expect($response->statusCode())->toBe(200)
        ->and($response->body())->toBe('success');
});

it('throws the 401 for a JSON request on a route without a permission requirement', function (): void {
    $guard = new FakeGuard(name: 'admin', attemptResult: false); // No user set

    $middleware = createMiddleware(guard: $guard);

    $request = (new Request(server: ['HTTP_ACCEPT' => 'application/json']))
        ->withRoute(TestControllerWithoutPermission::class, 'index');

    expect(captureHttpException($middleware, $request)->getStatusCode())->toBe(401);
});

it(
    'throws a 403 HttpException when the authenticated user is not an admin user on a gated route',
    function (): void {
        $guard = new FakeGuard(name: 'admin', attemptResult: false);

        // Authenticated as a non-admin user (not AdminUserInterface)
        $nonAdminUser = new class () implements AuthenticatableInterface
        {
            public function getAuthIdentifier(): int|string
            {
                return 99;
            }

            public function getAuthIdentifierName(): string
            {
                return 'id';
            }

            public function getAuthPassword(): string
            {
                return 'password';
            }

            public function getRememberToken(): ?string
            {
                return null;
            }

            public function setRememberToken(?string $token): void {}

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
        };
        $guard->setUser($nonAdminUser);

        $middleware = createMiddleware(guard: $guard);

        $request = (new Request())->withRoute(TestControllerWithPermission::class, 'create');

        $exception = captureHttpException($middleware, $request);

        expect($exception->getStatusCode())->toBe(403)
            ->and($exception->getMessage())->toBe('Forbidden.')
            ->and($exception->getContext())->toContain('not an admin user');
    },
);

it(
    'throws a 403 for an authenticated user that is not an admin user on a route without a permission',
    function (): void {
        $guard = new FakeGuard(name: 'admin', attemptResult: false);
        $guard->setUser(new FakeAuthenticatable(id: 99));

        $request = (new Request())->withRoute(TestControllerWithoutPermission::class, 'index');

        $exception = captureHttpException(createMiddleware(guard: $guard), $request);

        expect($exception->getStatusCode())->toBe(403)
            ->and($exception->getMessage())->toBe('Forbidden.')
            ->and($exception->getContext())->toContain("guard 'admin' is not an admin user");
    },
);

describe('class-level RequiresPermission', function (): void {
    it('denies an admin lacking the class-level permission on an action with no method attribute', function (): void {
        $guard = new FakeGuard(name: 'admin', attemptResult: false);
        $guard->setUser(createAdminUser(roles: [], permissionKeys: ['settings.view']));

        $request = (new Request())->withRoute(TestControllerWithClassPermission::class, 'index');

        $exception = captureHttpException(createMiddleware(guard: $guard), $request);

        expect($exception->getStatusCode())->toBe(403)
            ->and($exception->getContext())->toContain("'settings.manage'");
    });

    it('allows an admin holding the class-level permission', function (): void {
        $guard = new FakeGuard(name: 'admin', attemptResult: false);
        $guard->setUser(createAdminUser(roles: [], permissionKeys: ['settings.manage']));

        $request = (new Request())->withRoute(TestControllerWithClassPermission::class, 'index');

        $response = createMiddleware(guard: $guard)->handle($request, createSuccessNext());

        expect($response->statusCode())->toBe(200);
    });

    it('lets a method-level attribute replace the class-level one', function (): void {
        $guard = new FakeGuard(name: 'admin', attemptResult: false);
        $guard->setUser(createAdminUser(roles: [], permissionKeys: ['settings.view']));

        $request = (new Request())->withRoute(TestControllerWithClassPermission::class, 'show');

        $response = createMiddleware(guard: $guard)->handle($request, createSuccessNext());

        expect($response->statusCode())->toBe(200);
    });

    it('denies the class-level permission holder when the method requires another', function (): void {
        $guard = new FakeGuard(name: 'admin', attemptResult: false);
        $guard->setUser(createAdminUser(roles: [], permissionKeys: ['settings.manage']));

        $request = (new Request())->withRoute(TestControllerWithClassPermission::class, 'show');

        $exception = captureHttpException(createMiddleware(guard: $guard), $request);

        expect($exception->getStatusCode())->toBe(403)
            ->and($exception->getContext())->toContain("'settings.view'");
    });
});

describe('admin guard resolution through AuthManager', function (): void {
    beforeEach(function (): void {
        $session = new FakeSession();
        $session->start();

        $configRepository = new FakeConfigRepository([
            'admin-auth.guard' => 'admin',
            'authentication.remember.cookie.prefix' => 'remember_',
            'authentication.default.guard' => 'session',
            'authentication.guards' => [
                'session' => ['driver' => 'session', 'provider' => 'users'],
                'admin' => ['driver' => 'session', 'provider' => 'admins'],
            ],
            'authentication.providers' => [
                'users' => [],
                'admins' => ['class' => MiddlewareAdminProvider::class],
            ],
        ]);
        $authConfig = new AuthConfig($configRepository);

        // Same identifier in both stores: only the guard decides which user it is.
        $container = new Container();
        $container->instance(
            UserProviderInterface::class,
            new FakeUserProvider(users: [1 => new FakeAuthenticatable(id: 1)]),
        );
        $container->instance(
            MiddlewareAdminProvider::class,
            new MiddlewareAdminProvider(users: [1 => createAdminUser()]),
        );

        $this->authManager = new AuthManager(
            config: $authConfig,
            session: $session,
            providerResolver: new UserProviderResolver($authConfig, $container),
            eventDispatcher: new FakeEventDispatcher(),
            cookieJar: new FakeCookieJar(),
            rememberTokenManager: new RememberTokenManager(new FakeClock()),
            objectFactory: $container,
        );

        $this->middleware = new AdminAuthMiddleware(
            adminGuard: new AdminGuardResolver($this->authManager, new AdminAuthConfig($configRepository)),
            adminConfig: new StubAdminConfig(),
            permissionRegistry: new PermissionRegistry(),
        );
    });

    it('does not let a frontend login on the default guard into the admin area', function (): void {
        $this->authManager->guard()->loginById(1);

        $response = $this->middleware->handle(
            (new Request())->withRoute(TestControllerWithoutPermission::class, 'index'),
            createSuccessNext(),
        );

        expect($this->authManager->guard()->check())->toBeTrue()
            ->and($response->statusCode())->toBe(302)
            ->and($response->headers()['Location'])->toBe('/admin/login');
    });

    it('admits an admin logged in on the guard named by admin-auth.guard', function (): void {
        $this->authManager->guard('admin')->loginById(1);

        $response = $this->middleware->handle(
            (new Request())->withRoute(TestControllerWithoutPermission::class, 'index'),
            createSuccessNext(),
        );

        expect($response->body())->toBe('success')
            ->and($this->authManager->guard()->check())->toBeFalse();
    });
});

function inheritanceRequiredPermissionDenied(
    string $controller,
    string $action,
    string $grantedPermission,
): ?string {
    $guard = new FakeGuard(name: 'admin', attemptResult: false);
    $role = new Role();
    $role->id = 1;
    $role->name = 'Editor';
    $role->slug = 'editor';
    $guard->setUser(createAdminUser(roles: [$role], permissionKeys: [$grantedPermission]));

    try {
        createMiddleware(guard: $guard)->handle(
            (new Request())->withRoute($controller, $action),
            createSuccessNext(),
        );
    } catch (HttpException $exception) {
        return $exception->getContext();
    }

    return null;
}

it('requires the parent class RequiresPermission on a subclassed admin controller', function (): void {
    expect(inheritanceRequiredPermissionDenied(InheritanceClassPermissionChild::class, 'index', 'other.thing'))
        ->toContain('inherit.class')
        ->and(inheritanceRequiredPermissionDenied(InheritanceClassPermissionChild::class, 'index', 'inherit.class'))
        ->toBeNull();
});

it(
    'requires the parent method RequiresPermission when a subclass overrides the action without repeating it',
    function (): void {
        expect(inheritanceRequiredPermissionDenied(InheritanceMethodPermissionChild::class, 'edit', 'other.thing'))
            ->toContain('inherit.method')
            ->and(
                inheritanceRequiredPermissionDenied(InheritanceMethodPermissionChild::class, 'edit', 'inherit.method'),
            )
            ->toBeNull();
    },
);

it(
    'requires the parent RequiresPermission on an inherited action while the subclass permission wins on its override',
    function (): void {
        expect(inheritanceRequiredPermissionDenied(InheritanceTightenedPermissionChild::class, 'show', 'other.thing'))
            ->toContain('inherit.parent-show')
            ->and(
                inheritanceRequiredPermissionDenied(
                    InheritanceTightenedPermissionChild::class,
                    'index',
                    'inherit.parent-index',
                ),
            )
            ->toContain('inherit.child-index')
            ->and(
                inheritanceRequiredPermissionDenied(
                    InheritanceTightenedPermissionChild::class,
                    'index',
                    'inherit.child-index',
                ),
            )
            ->toBeNull();
    },
);

function adminIntendedSession(): FakeSession
{
    $session = new FakeSession();
    $session->start();

    return $session;
}

function adminBrowserRequest(
    string $uri,
    string $method = 'GET',
    string $accept = 'text/html',
): Request {
    return new Request(server: [
        'REQUEST_METHOD' => $method,
        'REQUEST_URI' => $uri,
        'HTTP_ACCEPT' => $accept,
    ]);
}

describe('remembering the intended admin URL', function (): void {
    it('remembers the path and query before redirecting to the admin login', function (): void {
        $session = adminIntendedSession();
        $middleware = createMiddleware(intendedUrl: new AdminIntendedUrl($session));

        $response = $middleware->handle(adminBrowserRequest('/admin/posts?page=2'), createSuccessNext());

        expect($response->statusCode())->toBe(302)
            ->and($response->headers()['Location'])->toBe('/admin/login')
            ->and($session->get(AdminIntendedUrl::SESSION_KEY))->toBe('/admin/posts?page=2');
    });

    it('forgets an earlier intended URL when it redirects a POST', function (): void {
        $session = adminIntendedSession();
        $session->set(AdminIntendedUrl::SESSION_KEY, '/admin/posts');
        $middleware = createMiddleware(intendedUrl: new AdminIntendedUrl($session));

        $response = $middleware->handle(adminBrowserRequest('/admin/posts', 'POST'), createSuccessNext());

        expect($response->statusCode())->toBe(302)
            ->and($session->get(AdminIntendedUrl::SESSION_KEY))->toBeNull();
    });

    it('remembers nothing for a request that wants JSON', function (): void {
        $session = adminIntendedSession();
        $middleware = createMiddleware(intendedUrl: new AdminIntendedUrl($session));

        $exception = captureHttpException(
            $middleware,
            adminBrowserRequest('/admin/posts', accept: 'application/json'),
        );

        expect($exception->getStatusCode())->toBe(401)
            ->and($session->get(AdminIntendedUrl::SESSION_KEY))->toBeNull();
    });

    it('remembers nothing for a stateless admin guard', function (): void {
        $session = adminIntendedSession();
        $middleware = createMiddleware(
            guard: new StatelessAdminGuard(name: 'admin-api', attemptResult: false),
            intendedUrl: new AdminIntendedUrl($session),
        );

        $exception = captureHttpException($middleware, adminBrowserRequest('/admin/api/v1/me'));

        expect($exception->getStatusCode())->toBe(401)
            ->and($session->get(AdminIntendedUrl::SESSION_KEY))->toBeNull();
    });

    it('remembers nothing for an admin who lacks the permission', function (): void {
        $session = adminIntendedSession();
        $guard = new FakeGuard(name: 'admin', attemptResult: false);
        $guard->setUser(createAdminUser(roles: []));
        $middleware = createMiddleware(guard: $guard, intendedUrl: new AdminIntendedUrl($session));

        $request = adminBrowserRequest('/admin/posts/create')
            ->withRoute(TestControllerWithPermission::class, 'create');
        $exception = captureHttpException($middleware, $request);

        expect($exception->getStatusCode())->toBe(403)
            ->and($session->get(AdminIntendedUrl::SESSION_KEY))->toBeNull();
    });

    it('still redirects to the admin login without an intended URL service', function (): void {
        $response = createMiddleware()->handle(adminBrowserRequest('/admin/posts'), createSuccessNext());

        expect($response->statusCode())->toBe(302)
            ->and($response->headers()['Location'])->toBe('/admin/login');
    });

    it('remembers a URL that stays on this host', function (string $requested): void {
        $session = adminIntendedSession();
        $middleware = createMiddleware(intendedUrl: new AdminIntendedUrl($session));

        $middleware->handle(adminBrowserRequest($requested), createSuccessNext());

        expect($session->get(AdminIntendedUrl::SESSION_KEY))->toBe('/evil.example/x');
    })->with([
        'two slashes' => ['//evil.example/x'],
        'slash and backslash' => ['/\\evil.example/x'],
    ]);
});
