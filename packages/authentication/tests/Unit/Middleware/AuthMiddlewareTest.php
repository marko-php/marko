<?php

declare(strict_types=1);

use Marko\Authentication\AuthManager;
use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Exceptions\UnauthenticatedException;
use Marko\Authentication\Http\IntendedUrl;
use Marko\Authentication\Middleware\AuthMiddleware;
use Marko\Authentication\Tests\Fixtures\BoundProviderResolver;
use Marko\Authentication\Tests\Fixtures\StatelessFakeGuard;
use Marko\Authentication\Token\RememberTokenManager;
use Marko\Core\Container\Container;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Middleware\MiddlewarePipeline;
use Marko\Testing\Fake\FakeAuthenticatable;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeCookieJar;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeSession;
use Marko\Testing\Fake\FakeUserProvider;

// Helper function to create AuthManager with authenticated user
function createAuthManagerWithUser(
    ?FakeAuthenticatable $user = null,
): AuthManager {
    $configRepo = new FakeConfigRepository([
        'authentication.remember.cookie.prefix' => 'remember_',
        'authentication.default.guard' => 'web',
        'authentication.guards' => [
            'web' => ['driver' => 'session', 'provider' => 'users'],
            'api' => ['driver' => 'token', 'provider' => 'users'],
        ],
    ]);

    $authConfig = new AuthConfig($configRepo);
    $session = new FakeSession();
    $session->start();
    $provider = $user !== null
        ? new FakeUserProvider([$user->getAuthIdentifier() => $user])
        : new FakeUserProvider();

    $manager = new AuthManager(
        config: $authConfig,
        session: $session,
        providerResolver: BoundProviderResolver::for($provider),
        eventDispatcher: new FakeEventDispatcher(),
        cookieJar: new FakeCookieJar(),
        rememberTokenManager: new RememberTokenManager(new FakeClock()),
        objectFactory: new Container(),
        guardDriverRegistry: StatelessFakeGuard::tokenDriverRegistry(),
    );

    // If user provided, authenticate them
    if ($user !== null) {
        $manager->attempt(['email' => 'test@example.com', 'password' => 'password']);
    }

    return $manager;
}

test('it allows authenticated users through', function (): void {
    $user = new FakeAuthenticatable(id: 1);
    $authManager = createAuthManagerWithUser($user);

    $middleware = new AuthMiddleware($authManager);

    $request = new Request();
    $expectedResponse = new Response(body: 'success', statusCode: 200);

    $response = $middleware->handle(
        $request,
        fn (Request $r) => $expectedResponse,
    );

    expect($response)->toBe($expectedResponse)
        ->and($response->statusCode())->toBe(200);
});

test('it blocks unauthenticated users', function (): void {
    $authManager = createAuthManagerWithUser(); // No user

    $middleware = new AuthMiddleware($authManager);

    $request = new Request();
    $nextCalled = false;

    $response = $middleware->handle(
        $request,
        function () use (&$nextCalled): Response {
            $nextCalled = true;

            return new Response(body: 'success', statusCode: 200);
        },
    );

    expect($nextCalled)->toBeFalse()
        ->and($response->statusCode())->not->toBe(200);
});

test('it throws 401 instead of redirecting for a stateless guard', function (): void {
    $middleware = new AuthMiddleware(
        auth: createAuthManagerWithUser(),
        guard: 'api',
        redirectTo: '/login',
    );

    expect(fn () => $middleware->handle(
        new Request(),
        fn (Request $r) => new Response(body: 'success', statusCode: 200),
    ))->toThrow(HttpException::class, 'Unauthorized.');
});

test("it sends the stateless guard's challenge in the WWW-Authenticate header", function (): void {
    $middleware = new AuthMiddleware(
        auth: createAuthManagerWithUser(),
        guard: 'api',
    );

    try {
        $middleware->handle(
            new Request(),
            fn (Request $r) => new Response(body: 'success', statusCode: 200),
        );
        $this->fail('Expected HttpException');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(401)
            ->and($exception->getHeaders())->toBe(['WWW-Authenticate' => 'Bearer']);
    }
});

test('it throws 401 instead of redirecting when the request wants JSON', function (): void {
    $middleware = new AuthMiddleware(
        auth: createAuthManagerWithUser(),
        guard: 'web',
        redirectTo: '/login',
    );

    try {
        $middleware->handle(
            new Request(server: ['HTTP_ACCEPT' => 'application/json']),
            fn (Request $r) => new Response(body: 'success', statusCode: 200),
        );
        $this->fail('Expected HttpException');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(401)
            ->and($exception->getHeaders())->toBeEmpty();
    }
});

test('it throws 401 instead of redirecting for a JSON body without an Accept preference', function (
    array $accept,
): void {
    $middleware = new AuthMiddleware(
        auth: createAuthManagerWithUser(),
        guard: 'web',
    );

    try {
        $middleware->handle(
            new Request(server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json', ...$accept]),
            fn (Request $r) => new Response(body: 'success'),
        );
        $this->fail('Expected HttpException');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(401)
            ->and($exception->getHeaders())->toBeEmpty();
    }
})->with([
    'no Accept header' => [[]],
    'Accept */*' => [['HTTP_ACCEPT' => '*/*']],
]);

test('it redirects a guest whose Accept prefers HTML over JSON', function (): void {
    $middleware = new AuthMiddleware(
        auth: createAuthManagerWithUser(),
        guard: 'web',
    );

    $response = $middleware->handle(
        new Request(server: ['HTTP_ACCEPT' => 'text/html, application/json;q=0.5']),
        fn (Request $r) => new Response(body: 'success'),
    );

    expect($response->statusCode())->toBe(302)
        ->and($response->headers()['Location'])->toBe('/login');
});

test('it still redirects a guest on a stateful guard for an HTML request', function (): void {
    $middleware = new AuthMiddleware(
        auth: createAuthManagerWithUser(),
        guard: 'web',
        redirectTo: '/login',
    );

    $response = $middleware->handle(
        new Request(server: ['HTTP_ACCEPT' => 'text/html,application/xhtml+xml']),
        fn (Request $r) => new Response(body: 'success', statusCode: 200),
    );

    expect($response->statusCode())->toBe(302)
        ->and($response->headers()['Location'])->toBe('/login');
});

test('it lets an authenticated request through a stateless guard', function (): void {
    $authManager = createAuthManagerWithUser();
    $guard = $authManager->guard('api');
    assert($guard instanceof StatelessFakeGuard);
    $guard->setUser(new FakeAuthenticatable(id: 7));

    $response = new AuthMiddleware(auth: $authManager, guard: 'api')->handle(
        new Request(),
        fn (Request $r) => new Response(body: 'success', statusCode: 200),
    );

    expect($response->statusCode())->toBe(200);
});

test('it throws a 401 HttpException when unauthenticated and redirectTo is null', function (): void {
    $middleware = new AuthMiddleware(
        auth: createAuthManagerWithUser(),
        guard: 'web',
        redirectTo: null,
    );

    try {
        $middleware->handle(
            new Request(),
            fn (Request $r) => new Response(body: 'success', statusCode: 200),
        );
        $this->fail('Expected HttpException');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(401)
            ->and($exception->getHeaders())->toBeEmpty();
    }
});

test('it renders the 401 as JSON or HTML through the pipeline for session and token guards', function (
    string $guard,
    string $accept,
    string $contentType,
): void {
    $authManager = createAuthManagerWithUser();
    $container = new Container();
    $container->instance(
        AuthMiddleware::class,
        new AuthMiddleware(auth: $authManager, guard: $guard, redirectTo: null),
    );

    $response = new MiddlewarePipeline($container)->process(
        [AuthMiddleware::class],
        new Request(server: ['HTTP_ACCEPT' => $accept]),
        fn (Request $r) => new Response(body: 'success', statusCode: 200),
    );

    expect($response->statusCode())->toBe(401)
        ->and($response->headers()['Content-Type'])->toContain($contentType)
        ->and($response->body())->toContain('Unauthorized')
        ->not->toContain('success');
})->with([
    'session guard, JSON' => ['web', 'application/json', 'application/json'],
    'session guard, HTML' => ['web', 'text/html', 'text/html'],
    'token guard, JSON' => ['api', 'application/vnd.api+json', 'application/json'],
    'token guard, HTML' => ['api', 'text/html', 'text/html'],
]);

test('it redirects for web guard when unauthenticated', function (): void {
    $authManager = createAuthManagerWithUser();

    $middleware = new AuthMiddleware(
        auth: $authManager,
        guard: 'web',
        redirectTo: '/login',
    );

    $request = new Request();

    $response = $middleware->handle(
        $request,
        fn (Request $r) => new Response(body: 'success', statusCode: 200),
    );

    expect($response->statusCode())->toBe(302)
        ->and($response->headers())->toHaveKey('Location')
        ->and($response->headers()['Location'])->toBe('/login');
});

test('it supports specifying guard via parameter', function (): void {
    $user = new FakeAuthenticatable(id: 1);
    $configRepo = new FakeConfigRepository([
        'authentication.remember.cookie.prefix' => 'remember_',
        'authentication.default.guard' => 'web',
        'authentication.guards' => [
            'web' => ['driver' => 'session', 'provider' => 'users'],
            'api' => ['driver' => 'token', 'provider' => 'users'],
        ],
    ]);

    $authConfig = new AuthConfig($configRepo);
    $session = new FakeSession();
    $session->start();
    $provider = new FakeUserProvider([1 => $user]);

    $authManager = new AuthManager(
        config: $authConfig,
        session: $session,
        providerResolver: BoundProviderResolver::for($provider),
        eventDispatcher: new FakeEventDispatcher(),
        cookieJar: new FakeCookieJar(),
        rememberTokenManager: new RememberTokenManager(new FakeClock()),
        objectFactory: new Container(),
        guardDriverRegistry: StatelessFakeGuard::tokenDriverRegistry(),
    );

    // Authenticate on web guard
    $authManager->attempt(['email' => 'test@example.com', 'password' => 'password']);

    // Middleware using 'api' guard should fail (user not authenticated on api guard)
    $middleware = new AuthMiddleware(
        auth: $authManager,
        guard: 'api',
    );

    // The user is authenticated on the web guard only, so the API guard rejects the request
    expect(fn () => $middleware->handle(
        new Request(),
        fn (Request $r) => new Response(body: 'success', statusCode: 200),
    ))->toThrow(HttpException::class);
});

test('it uses default guard when not specified', function (): void {
    $user = new FakeAuthenticatable(id: 1);
    $authManager = createAuthManagerWithUser($user);

    // Middleware without guard parameter uses default (web)
    $middleware = new AuthMiddleware(
        auth: $authManager,
    );

    $request = new Request();
    $expectedResponse = new Response(body: 'success', statusCode: 200);

    $response = $middleware->handle(
        $request,
        fn (Request $r) => $expectedResponse,
    );

    // User is authenticated on default guard, so request passes through
    expect($response)->toBe($expectedResponse)
        ->and($response->statusCode())->toBe(200);
});

test('it throws an UnauthenticatedException carrying the challenge for a stateless guard', function (): void {
    $middleware = new AuthMiddleware(
        auth: createAuthManagerWithUser(),
        guard: 'api',
    );

    try {
        $middleware->handle(
            new Request(),
            fn (Request $r) => new Response(body: 'success', statusCode: 200),
        );
        $this->fail('Expected UnauthenticatedException');
    } catch (UnauthenticatedException $exception) {
        expect($exception->getHeaders())->toBe(['WWW-Authenticate' => 'Bearer'])
            ->and($exception->getContext())->toContain("'api'");
    }
});

test('it throws an UnauthenticatedException with no challenge for JSON on a stateful guard', function (): void {
    $middleware = new AuthMiddleware(
        auth: createAuthManagerWithUser(),
        guard: 'web',
    );

    try {
        $middleware->handle(
            new Request(server: ['HTTP_ACCEPT' => 'application/json']),
            fn (Request $r) => new Response(body: 'success', statusCode: 200),
        );
        $this->fail('Expected UnauthenticatedException');
    } catch (UnauthenticatedException $exception) {
        expect($exception->getStatusCode())->toBe(401)
            ->and($exception->getHeaders())->toBeEmpty()
            ->and($exception->getContext())->toContain("'web'");
    }
});

/**
 * A started FakeSession for the IntendedUrl an AuthMiddleware remembers into.
 */
function authMiddlewareIntendedSession(): FakeSession
{
    $session = new FakeSession();
    $session->start();

    return $session;
}

/**
 * An AuthMiddleware on the given guard that remembers into the given session.
 */
function authMiddlewareRemembering(
    FakeSession $session,
    ?FakeAuthenticatable $user = null,
    string $guard = 'web',
    ?string $redirectTo = '/login',
): AuthMiddleware {
    return new AuthMiddleware(
        auth: createAuthManagerWithUser($user),
        guard: $guard,
        redirectTo: $redirectTo,
        intendedUrl: new IntendedUrl($session),
    );
}

/**
 * The intended URL stored in the given session, or null.
 */
function authMiddlewareRemembered(
    FakeSession $session,
): ?string {
    return $session->get(IntendedUrl::SESSION_KEY);
}

describe('remembering the intended URL', function (): void {
    it('redirects an unauthenticated GET to login and remembers its path and query', function (): void {
        $session = authMiddlewareIntendedSession();

        $response = authMiddlewareRemembering($session)->handle(
            new Request(server: [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/orders?page=2',
                'HTTP_ACCEPT' => 'text/html',
            ]),
            fn (Request $r) => new Response(body: 'success'),
        );

        expect($response->statusCode())->toBe(302)
            ->and($response->headers()['Location'])->toBe('/login')
            ->and(authMiddlewareRemembered($session))->toBe('/orders?page=2');
    });

    it('remembers nothing for a request that wants JSON', function (): void {
        $session = authMiddlewareIntendedSession();

        expect(fn () => authMiddlewareRemembering($session)->handle(
            new Request(server: ['REQUEST_URI' => '/orders', 'HTTP_ACCEPT' => 'application/json']),
            fn (Request $r) => new Response(body: 'success'),
        ))->toThrow(HttpException::class, 'Unauthorized.')
            ->and(authMiddlewareRemembered($session))->toBeNull();
    });

    it('remembers nothing for a stateless guard', function (): void {
        $session = authMiddlewareIntendedSession();

        expect(fn () => authMiddlewareRemembering($session, guard: 'api')->handle(
            new Request(server: ['REQUEST_URI' => '/orders', 'HTTP_ACCEPT' => 'text/html']),
            fn (Request $r) => new Response(body: 'success'),
        ))->toThrow(HttpException::class, 'Unauthorized.')
            ->and(authMiddlewareRemembered($session))->toBeNull();
    });

    it('remembers nothing when redirectTo is null', function (): void {
        $session = authMiddlewareIntendedSession();

        expect(fn () => authMiddlewareRemembering($session, redirectTo: null)->handle(
            new Request(server: ['REQUEST_URI' => '/orders', 'HTTP_ACCEPT' => 'text/html']),
            fn (Request $r) => new Response(body: 'success'),
        ))->toThrow(HttpException::class, 'Unauthorized.')
            ->and(authMiddlewareRemembered($session))->toBeNull();
    });

    it('remembers nothing for a signed-in user', function (): void {
        $session = authMiddlewareIntendedSession();

        $response = authMiddlewareRemembering($session, new FakeAuthenticatable())->handle(
            new Request(server: ['REQUEST_URI' => '/orders', 'HTTP_ACCEPT' => 'text/html']),
            fn (Request $r) => new Response(body: 'success'),
        );

        expect($response->statusCode())->toBe(200)
            ->and(authMiddlewareRemembered($session))->toBeNull();
    });

    it('still redirects when intendedUrl is null', function (): void {
        $middleware = new AuthMiddleware(
            auth: createAuthManagerWithUser(),
            guard: 'web',
            intendedUrl: null,
        );

        $response = $middleware->handle(
            new Request(server: ['REQUEST_URI' => '/orders', 'HTTP_ACCEPT' => 'text/html']),
            fn (Request $r) => new Response(body: 'success'),
        );

        expect($response->statusCode())->toBe(302)
            ->and($response->headers()['Location'])->toBe('/login');
    });

    it('forgets an earlier intended URL when it redirects a POST', function (): void {
        $session = authMiddlewareIntendedSession();
        $session->set(IntendedUrl::SESSION_KEY, '/orders');

        $response = authMiddlewareRemembering($session)->handle(
            new Request(server: [
                'REQUEST_METHOD' => 'POST',
                'REQUEST_URI' => '/orders',
                'HTTP_ACCEPT' => 'text/html',
            ]),
            fn (Request $r) => new Response(body: 'success'),
        );

        expect($response->statusCode())->toBe(302)
            ->and(authMiddlewareRemembered($session))->toBeNull();
    });

    it('remembers a URL that stays on this host', function (string $requested): void {
        $session = authMiddlewareIntendedSession();

        authMiddlewareRemembering($session)->handle(
            new Request(server: ['REQUEST_URI' => $requested, 'HTTP_ACCEPT' => 'text/html']),
            fn (Request $r) => new Response(body: 'success'),
        );

        expect(authMiddlewareRemembered($session))->toBe('/evil.example/x');
    })->with([
        'two slashes' => ['//evil.example/x'],
        'slash and backslash' => ['/\\evil.example/x'],
    ]);
});
