<?php

declare(strict_types=1);

use Marko\Core\Container\ContainerInterface;
use Marko\PageCache\Attributes\Cacheable;
use Marko\PageCache\CacheabilityChecker;
use Marko\PageCache\CachePolicy;
use Marko\PageCache\Config\PageCacheConfig;
use Marko\PageCache\Contracts\CacheTagProviderInterface;
use Marko\PageCache\Contracts\PageCacheInterface;
use Marko\PageCache\Exceptions\PageCacheException;
use Marko\PageCache\Middleware\PageCacheMiddleware;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\MatchedRoute;
use Marko\Routing\RouteDefinition;
use Marko\Routing\RouteMatcherInterface;
use Marko\Testing\Fake\FakeConfigRepository;
use Time\Duration;

// ─── Fake PageCacheInterface ──────────────────────────────────────────────────

class FakePageCache implements PageCacheInterface
{
    public ?Response $lookupResult = null;

    public ?Response $storeResult = null;

    public ?CachePolicy $storedPolicy = null;

    public int $lookupCount = 0;

    /** @var array<string>|null */
    public ?array $lookupQueryParams = null;

    public function lookup(
        Request $request,
        array $queryParams,
    ): ?Response {
        $this->lookupCount++;
        $this->lookupQueryParams = $queryParams;

        return $this->lookupResult;
    }

    public function store(
        Request $request,
        Response $response,
        CachePolicy $policy,
    ): Response {
        $this->storedPolicy = $policy;

        return $this->storeResult ?? $response;
    }

    public function purgeUrl(
        string $url,
    ): bool {
        return true;
    }

    public function purgeTag(
        string $tag,
    ): bool {
        return true;
    }

    public function clear(): bool
    {
        return true;
    }
}

// ─── Controller fixture for attribute testing ─────────────────────────────────

class MiddlewareCacheableController
{
    #[Cacheable(ttlSeconds: 3600, tags: ['products'])]
    public function index(): void {}

    public function show(): void {}

    #[Cacheable(ttlSeconds: 0)]
    public function noTtl(): void {}

    #[Cacheable(ttlSeconds: 600, query: ['page', 'sort'])]
    public function indexWithQuery(): void {}

    #[Cacheable(ttlSeconds: 3600, tags: ['static-a', 'static-b'], provider: FakeCacheTagProvider::class)]
    public function indexWithProvider(): void {}

    #[Cacheable(ttlSeconds: 3600, tags: ['static-a'], provider: FakeCacheTagProvider::class)]
    public function indexWithProviderOverlap(): void {}

    #[Cacheable(ttlSeconds: 3600, tags: ['static-a'], provider: NotACacheTagProvider::class)]
    public function indexWithInvalidProvider(): void {}
}

// ─── Fake CacheTagProvider ────────────────────────────────────────────────────

class FakeCacheTagProvider implements CacheTagProviderInterface
{
    /** @var array<string> */
    public array $tagsToReturn = ['dynamic-1', 'dynamic-2'];

    /** @return array<string> */
    public function tags(
        Request $request,
        Cacheable $attribute,
    ): array {
        return $this->tagsToReturn;
    }
}

class NotACacheTagProvider
{
    // intentionally does not implement CacheTagProviderInterface
}

// ─── Fake ContainerInterface ──────────────────────────────────────────────────

class FakeContainer implements ContainerInterface
{
    /** @var array<string, object> */
    public array $instances = [];

    public bool $getCalled = false;

    public ?string $lastGetId = null;

    public function get(
        string $id,
    ): mixed {
        $this->getCalled = true;
        $this->lastGetId = $id;

        return $this->instances[$id] ?? new $id();
    }

    public function has(
        string $id,
    ): bool {
        return isset($this->instances[$id])
            || class_exists($id);
    }

    public function bind(
        string $interface,
        string|Closure $implementation,
    ): void {}

    public function singleton(string $id): void {}

    public function instance(
        string $id,
        object $instance,
    ): void {
        $this->instances[$id] = $instance;
    }

    public function call(
        Closure $callable,
        array $arguments = [],
    ): mixed {
        return $callable(...$arguments);
    }

    public function resolvedInstances(
        ?string $interface = null,
    ): array {
        return $this->instances;
    }
}

// ─── Helpers ──────────────────────────────────────────────────────────────────

function makeMiddlewareChecker(
    RouteMatcherInterface $matcher,
    array $methods = ['GET', 'HEAD'],
    array $statusCodes = [200],
    array $bypassCookies = ['marko_session', 'remember_*'],
    array $trustedHosts = [],
    ?string $sessionCookieName = null,
): CacheabilityChecker {
    $values = [
        'page-cache.cacheable_methods' => $methods,
        'page-cache.cacheable_status_codes' => $statusCodes,
        'page-cache.bypass_cookies' => $bypassCookies,
        'page-cache.trusted_hosts' => $trustedHosts,
    ];

    if ($sessionCookieName !== null) {
        $values['session.cookie.name'] = $sessionCookieName;
    }

    return new CacheabilityChecker($matcher, new PageCacheConfig(new FakeConfigRepository($values)));
}

function makeNullRouteMatcher(): RouteMatcherInterface
{
    return new class () implements RouteMatcherInterface
    {
        public function allowedMethods(
            string $path,
        ): array {
            return [];
        }

        public function match(
            string $method,
            string $path,
        ): ?MatchedRoute {
            return null;
        }
    };
}

function makeMatcherForController(
    string $action,
): RouteMatcherInterface {
    return new readonly class ($action) implements RouteMatcherInterface
    {
        public function allowedMethods(
            string $path,
        ): array {
            return [];
        }

        public function __construct(private string $action) {}

        public function match(
            string $method,
            string $path,
        ): ?MatchedRoute {
            $route = new RouteDefinition(
                method: $method,
                path: $path,
                controller: MiddlewareCacheableController::class,
                action: $this->action,
            );

            return new MatchedRoute($route);
        }
    };
}

function makeMiddlewareRequest(
    string $method = 'GET',
    string $uri = '/',
): Request {
    return new Request(server: ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri]);
}

function makeMiddlewareResponse(
    int $statusCode = 200,
    array $headers = [],
    string $body = 'body',
): Response {
    return new Response(body: $body, statusCode: $statusCode, headers: $headers);
}

function makeMiddlewareContainer(): FakeContainer
{
    return new FakeContainer();
}

// ─── Tests ────────────────────────────────────────────────────────────────────

it('neither looks up nor stores a page for a request carrying the session cookie', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('index'));
    $cache = new FakePageCache();
    $cache->lookupResult = makeMiddlewareResponse(body: "Alice's cached orders");
    $middleware = new PageCacheMiddleware($cache, $checker, makeMiddlewareContainer());

    $request = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/account/orders'],
        cookies: ['marko_session' => 'alice-session-id'],
    );
    $fresh = makeMiddlewareResponse(body: "Alice's orders");

    $result = $middleware->handle($request, fn (Request $r): Response => $fresh);

    expect($result)->toBe($fresh)
        ->and($cache->lookupCount)->toBe(0)
        ->and($cache->storedPolicy)->toBeNull();
});

it('neither looks up nor stores a page for a request carrying an Authorization header', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('index'));
    $cache = new FakePageCache();
    $middleware = new PageCacheMiddleware($cache, $checker, makeMiddlewareContainer());

    $request = new Request(server: [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/account/orders',
        'HTTP_AUTHORIZATION' => 'Bearer secret-token',
    ]);
    $fresh = makeMiddlewareResponse();

    $result = $middleware->handle($request, fn (Request $r): Response => $fresh);

    expect($result)->toBe($fresh)
        ->and($cache->lookupCount)->toBe(0)
        ->and($cache->storedPolicy)->toBeNull();
});

it('neither looks up nor stores a page for a request carrying a configured auth cookie', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('index'));
    $cache = new FakePageCache();
    $middleware = new PageCacheMiddleware($cache, $checker, makeMiddlewareContainer());

    $request = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/account/orders'],
        cookies: ['remember_web' => '1|token'],
    );
    $fresh = makeMiddlewareResponse();

    $result = $middleware->handle($request, fn (Request $r): Response => $fresh);

    expect($result)->toBe($fresh)
        ->and($cache->lookupCount)->toBe(0)
        ->and($cache->storedPolicy)->toBeNull();
});

it('does not store a response that started a session during the request', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('index'));
    $cache = new FakePageCache();
    $middleware = new PageCacheMiddleware($cache, $checker, makeMiddlewareContainer());

    $request = makeMiddlewareRequest('GET', '/products');
    $fresh = makeMiddlewareResponse(headers: ['Set-Cookie' => 'marko_session=new-id; Path=/; HttpOnly']);

    $result = $middleware->handle($request, fn (Request $r): Response => $fresh);

    expect($result)->toBe($fresh)
        ->and($cache->lookupCount)->toBe(1)
        ->and($cache->storedPolicy)->toBeNull();
});

it('still serves and stores pages for anonymous requests with unrelated cookies', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('index'));
    $cache = new FakePageCache();
    $middleware = new PageCacheMiddleware($cache, $checker, makeMiddlewareContainer());

    $request = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/products'],
        cookies: ['_ga' => 'GA1.2.3'],
    );

    $middleware->handle($request, fn (Request $r): Response => makeMiddlewareResponse());

    expect($cache->lookupCount)->toBe(1)
        ->and($cache->storedPolicy)->toBeInstanceOf(CachePolicy::class);
});

it('passes through when the request is not cacheable by HTTP method', function (): void {
    $checker = makeMiddlewareChecker(makeNullRouteMatcher(), methods: ['GET', 'HEAD']);
    $cache = new FakePageCache();
    $container = makeMiddlewareContainer();
    $middleware = new PageCacheMiddleware($cache, $checker, $container);

    $postRequest = makeMiddlewareRequest('POST');
    $expectedResponse = makeMiddlewareResponse();

    $next = fn (Request $r): Response => $expectedResponse;

    $result = $middleware->handle($postRequest, $next);

    expect($result)->toBe($expectedResponse);
});

it('passes through when the matched route has no Cacheable attribute', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('show'));
    $cache = new FakePageCache();
    $container = makeMiddlewareContainer();
    $middleware = new PageCacheMiddleware($cache, $checker, $container);

    $request = makeMiddlewareRequest('GET', '/products/1');
    $expectedResponse = makeMiddlewareResponse();

    $next = fn (Request $r): Response => $expectedResponse;

    $result = $middleware->handle($request, $next);

    expect($result)->toBe($expectedResponse);
});

it('returns the cached response when lookup hits', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('index'));
    $cache = new FakePageCache();
    $cachedResponse = makeMiddlewareResponse(body: 'cached');
    $cache->lookupResult = $cachedResponse;
    $container = makeMiddlewareContainer();
    $middleware = new PageCacheMiddleware($cache, $checker, $container);

    $request = makeMiddlewareRequest('GET', '/products');
    $nextCalled = false;
    $next = function (Request $r) use (&$nextCalled): Response {
        $nextCalled = true;

        return makeMiddlewareResponse(body: 'fresh');
    };

    $result = $middleware->handle($request, $next);

    expect($result)->toBe($cachedResponse)
        ->and($nextCalled)->toBeFalse();
});

it('calls the next handler when lookup misses', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('index'));
    $cache = new FakePageCache();
    $cache->lookupResult = null;
    $container = makeMiddlewareContainer();
    $middleware = new PageCacheMiddleware($cache, $checker, $container);

    $request = makeMiddlewareRequest('GET', '/products');
    $freshResponse = makeMiddlewareResponse(body: 'fresh');
    $nextCalled = false;
    $next = function (Request $r) use (&$nextCalled, $freshResponse): Response {
        $nextCalled = true;

        return $freshResponse;
    };

    $result = $middleware->handle($request, $next);

    expect($nextCalled)->toBeTrue()
        ->and($result)->toBe($freshResponse);
});

it('stores the response when the response is cacheable', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('index'));
    $cache = new FakePageCache();
    $cache->lookupResult = null;
    $container = makeMiddlewareContainer();
    $middleware = new PageCacheMiddleware($cache, $checker, $container);

    $request = makeMiddlewareRequest('GET', '/products');
    $freshResponse = makeMiddlewareResponse(statusCode: 200);
    $next = fn (Request $r): Response => $freshResponse;

    $middleware->handle($request, $next);

    expect($cache->storedPolicy)->toBeInstanceOf(CachePolicy::class);
});

it('does not store responses that are not cacheable', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('index'), statusCodes: [200]);
    $cache = new FakePageCache();
    $cache->lookupResult = null;
    $container = makeMiddlewareContainer();
    $middleware = new PageCacheMiddleware($cache, $checker, $container);

    $request = makeMiddlewareRequest('GET', '/products');
    $errorResponse = makeMiddlewareResponse(statusCode: 500);
    $next = fn (Request $r): Response => $errorResponse;

    $result = $middleware->handle($request, $next);

    expect($cache->storedPolicy)->toBeNull()
        ->and($result)->toBe($errorResponse);
});

it('builds the cache policy with the attribute\'s ttlSeconds as a Duration', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('index'));
    $cache = new FakePageCache();
    $cache->lookupResult = null;
    $container = makeMiddlewareContainer();
    $middleware = new PageCacheMiddleware($cache, $checker, $container);

    $request = makeMiddlewareRequest('GET', '/products');
    $freshResponse = makeMiddlewareResponse(statusCode: 200);
    $next = fn (Request $r): Response => $freshResponse;

    $middleware->handle($request, $next);

    expect($cache->storedPolicy)->toBeInstanceOf(CachePolicy::class)
        ->and($cache->storedPolicy->ttl)->toEqual(Duration::fromSeconds(3600))
        ->and($cache->storedPolicy->tags)->toBe(['products']);
});

it('builds a policy with a zero Duration when ttlSeconds is 0', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('noTtl'));
    $cache = new FakePageCache();
    $middleware = new PageCacheMiddleware($cache, $checker, makeMiddlewareContainer());

    $middleware->handle(
        makeMiddlewareRequest('GET', '/products'),
        fn (Request $r): Response => makeMiddlewareResponse(statusCode: 200),
    );

    expect($cache->storedPolicy->ttl)->toEqual(Duration::fromSeconds(0));
});

it(
    'returns the Response value returned by store (not the original) so proxy drivers can decorate headers',
    function (): void {
        $checker = makeMiddlewareChecker(makeMatcherForController('index'));
        $cache = new FakePageCache();
        $cache->lookupResult = null;
        $decoratedResponse = makeMiddlewareResponse(body: 'decorated');
        $cache->storeResult = $decoratedResponse;
        $container = makeMiddlewareContainer();
        $middleware = new PageCacheMiddleware($cache, $checker, $container);

        $request = makeMiddlewareRequest('GET', '/products');
        $freshResponse = makeMiddlewareResponse(statusCode: 200, body: 'fresh');
        $next = fn (Request $r): Response => $freshResponse;

        $result = $middleware->handle($request, $next);

        expect($result)->toBe($decoratedResponse);
    },
);

it('stores cached response with only static tags when no provider is configured', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('index'));
    $cache = new FakePageCache();
    $cache->lookupResult = null;
    $container = makeMiddlewareContainer();
    $middleware = new PageCacheMiddleware($cache, $checker, $container);

    $request = makeMiddlewareRequest('GET', '/products');
    $freshResponse = makeMiddlewareResponse(statusCode: 200);
    $next = fn (Request $r): Response => $freshResponse;

    $middleware->handle($request, $next);

    expect($cache->storedPolicy)->toBeInstanceOf(CachePolicy::class)
        ->and($cache->storedPolicy->tags)->toBe(['products'])
        ->and($container->getCalled)->toBeFalse();
});

it('stores cached response with merged static and provider tags when provider is configured', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('indexWithProvider'));
    $cache = new FakePageCache();
    $cache->lookupResult = null;
    $container = makeMiddlewareContainer();
    $provider = new FakeCacheTagProvider();
    $provider->tagsToReturn = ['dynamic-1', 'dynamic-2'];
    $container->instance(FakeCacheTagProvider::class, $provider);
    $middleware = new PageCacheMiddleware($cache, $checker, $container);

    $request = makeMiddlewareRequest('GET', '/products');
    $freshResponse = makeMiddlewareResponse(statusCode: 200);
    $next = fn (Request $r): Response => $freshResponse;

    $middleware->handle($request, $next);

    expect($cache->storedPolicy)->toBeInstanceOf(CachePolicy::class)
        ->and($cache->storedPolicy->tags)->toBe(['static-a', 'static-b', 'dynamic-1', 'dynamic-2']);
});

it('resolves the provider class from the container', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('indexWithProvider'));
    $cache = new FakePageCache();
    $cache->lookupResult = null;
    $container = makeMiddlewareContainer();
    $provider = new FakeCacheTagProvider();
    $container->instance(FakeCacheTagProvider::class, $provider);
    $middleware = new PageCacheMiddleware($cache, $checker, $container);

    $request = makeMiddlewareRequest('GET', '/products');
    $freshResponse = makeMiddlewareResponse(statusCode: 200);
    $next = fn (Request $r): Response => $freshResponse;

    $middleware->handle($request, $next);

    expect($container->getCalled)->toBeTrue()
        ->and($container->lastGetId)->toBe(FakeCacheTagProvider::class);
});

it('deduplicates tags when provider returns tags already present in the static list', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('indexWithProviderOverlap'));
    $cache = new FakePageCache();
    $cache->lookupResult = null;
    $container = makeMiddlewareContainer();
    $provider = new FakeCacheTagProvider();
    $provider->tagsToReturn = ['static-a', 'dynamic-1'];
    $container->instance(FakeCacheTagProvider::class, $provider);
    $middleware = new PageCacheMiddleware($cache, $checker, $container);

    $request = makeMiddlewareRequest('GET', '/products');
    $freshResponse = makeMiddlewareResponse(statusCode: 200);
    $next = fn (Request $r): Response => $freshResponse;

    $middleware->handle($request, $next);

    expect($cache->storedPolicy)->toBeInstanceOf(CachePolicy::class)
        ->and($cache->storedPolicy->tags)->toBe(['static-a', 'dynamic-1']);
});

it('preserves the order of static tags before provider tags after deduplication', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('indexWithProvider'));
    $cache = new FakePageCache();
    $cache->lookupResult = null;
    $container = makeMiddlewareContainer();
    $provider = new FakeCacheTagProvider();
    $provider->tagsToReturn = ['dynamic-1', 'static-a'];
    $container->instance(FakeCacheTagProvider::class, $provider);
    $middleware = new PageCacheMiddleware($cache, $checker, $container);

    $request = makeMiddlewareRequest('GET', '/products');
    $freshResponse = makeMiddlewareResponse(statusCode: 200);
    $next = fn (Request $r): Response => $freshResponse;

    $middleware->handle($request, $next);

    expect($cache->storedPolicy)->toBeInstanceOf(CachePolicy::class)
        ->and($cache->storedPolicy->tags)->toBe(['static-a', 'static-b', 'dynamic-1']);
});

it(
    'throws PageCacheException when the resolved provider does not implement CacheTagProviderInterface',
    function (): void {
        $checker = makeMiddlewareChecker(makeMatcherForController('indexWithInvalidProvider'));
        $cache = new FakePageCache();
        $cache->lookupResult = null;
        $container = makeMiddlewareContainer();
        $container->instance(NotACacheTagProvider::class, new NotACacheTagProvider());
        $middleware = new PageCacheMiddleware($cache, $checker, $container);

        $request = makeMiddlewareRequest('GET', '/products');
        $freshResponse = makeMiddlewareResponse(statusCode: 200);
        $next = fn (Request $r): Response => $freshResponse;

        expect(fn () => $middleware->handle($request, $next))->toThrow(PageCacheException::class);
    },
);

it('does not invoke the provider on cache hits', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('indexWithProvider'));
    $cache = new FakePageCache();
    $cachedResponse = makeMiddlewareResponse(body: 'cached');
    $cache->lookupResult = $cachedResponse;
    $container = makeMiddlewareContainer();
    $middleware = new PageCacheMiddleware($cache, $checker, $container);

    $request = makeMiddlewareRequest('GET', '/products');
    $next = fn (Request $r): Response => makeMiddlewareResponse(body: 'fresh');

    $middleware->handle($request, $next);

    expect($container->getCalled)->toBeFalse();
});

it('does not invoke the provider when the response is not cacheable', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('indexWithProvider'), statusCodes: [200]);
    $cache = new FakePageCache();
    $cache->lookupResult = null;
    $container = makeMiddlewareContainer();
    $middleware = new PageCacheMiddleware($cache, $checker, $container);

    $request = makeMiddlewareRequest('GET', '/products');
    $errorResponse = makeMiddlewareResponse(statusCode: 500);
    $next = fn (Request $r): Response => $errorResponse;

    $middleware->handle($request, $next);

    expect($container->getCalled)->toBeFalse();
});

it('passes the route query allowlist to lookup and store', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('indexWithQuery'));
    $cache = new FakePageCache();
    $middleware = new PageCacheMiddleware($cache, $checker, makeMiddlewareContainer());

    $middleware->handle(makeMiddlewareRequest(uri: '/blog?page=2'), fn () => makeMiddlewareResponse());

    expect($cache->lookupQueryParams)->toBe(['page', 'sort'])
        ->and($cache->storedPolicy?->queryParams)->toBe(['page', 'sort']);
});

it('does not store a response that varies on a header the request carries', function (): void {
    $cache = new FakePageCache();
    $middleware = new PageCacheMiddleware(
        $cache,
        makeMiddlewareChecker(makeMatcherForController('index')),
        makeMiddlewareContainer(),
    );
    $request = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/products', 'HTTP_ORIGIN' => 'https://a.test'],
    );

    $response = $middleware->handle($request, fn () => makeMiddlewareResponse(headers: ['Vary' => 'Origin']));

    expect($cache->storedPolicy)->toBeNull()
        ->and($response->body())->toBe('body');
});

it('never stores a response that varies on every header', function (): void {
    $cache = new FakePageCache();
    $middleware = new PageCacheMiddleware(
        $cache,
        makeMiddlewareChecker(makeMatcherForController('index')),
        makeMiddlewareContainer(),
    );

    $middleware->handle(
        makeMiddlewareRequest(uri: '/products'),
        fn () => makeMiddlewareResponse(headers: ['Vary' => '*']),
    );

    expect($cache->storedPolicy)->toBeNull();
});

it('still stores a response that varies only on Accept-Encoding', function (): void {
    $cache = new FakePageCache();
    $middleware = new PageCacheMiddleware(
        $cache,
        makeMiddlewareChecker(makeMatcherForController('index')),
        makeMiddlewareContainer(),
    );
    $request = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/products', 'HTTP_ACCEPT_ENCODING' => 'gzip'],
    );

    $middleware->handle($request, fn () => makeMiddlewareResponse(headers: ['Vary' => 'Accept-Encoding']));

    expect($cache->storedPolicy)->not->toBeNull();
});

it('does not serve a cached page to a request with an undeclared query parameter', function (): void {
    $cache = new FakePageCache();
    $cache->lookupResult = makeMiddlewareResponse(body: 'cached');
    $middleware = new PageCacheMiddleware(
        $cache,
        makeMiddlewareChecker(makeMatcherForController('indexWithQuery')),
        makeMiddlewareContainer(),
    );
    $request = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/blog?evil=1'],
        query: ['evil' => '1'],
    );

    $response = $middleware->handle($request, fn () => makeMiddlewareResponse(body: 'fresh'));

    expect($response->body())->toBe('fresh')
        ->and($cache->lookupCount)->toBe(0)
        ->and($cache->storedPolicy)->toBeNull();
});

it('still caches a request whose query parameters are all declared', function (): void {
    $cache = new FakePageCache();
    $middleware = new PageCacheMiddleware(
        $cache,
        makeMiddlewareChecker(makeMatcherForController('indexWithQuery')),
        makeMiddlewareContainer(),
    );
    $request = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/blog?page=2'],
        query: ['page' => '2'],
    );

    $middleware->handle($request, fn () => makeMiddlewareResponse());

    expect($cache->lookupCount)->toBe(1)
        ->and($cache->storedPolicy)->not->toBeNull();
});

it('bypasses the cache for a raw query pair PHP drops', function (string $uri): void {
    $cache = new FakePageCache();
    $middleware = new PageCacheMiddleware(
        $cache,
        makeMiddlewareChecker(makeMatcherForController('indexWithQuery')),
        makeMiddlewareContainer(),
    );
    parse_str(substr((string) strstr($uri, '?'), 1), $query);
    $request = new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri], query: $query);

    $middleware->handle($request, fn () => makeMiddlewareResponse());

    expect($cache->lookupCount)->toBe(0)
        ->and($cache->storedPolicy)->toBeNull();
})->with([
    'empty name' => ['/page?=payload'],
    'empty query' => ['/page?'],
    'trailing ampersand' => ['/page?page=2&'],
    'encoded space name' => ['/page?%20=payload'],
    'plus name' => ['/page?+=payload'],
]);

it('passes an empty query allowlist when the route lists no query parameters', function (): void {
    $checker = makeMiddlewareChecker(makeMatcherForController('index'));
    $cache = new FakePageCache();
    $middleware = new PageCacheMiddleware($cache, $checker, makeMiddlewareContainer());

    $middleware->handle(makeMiddlewareRequest(uri: '/products'), fn () => makeMiddlewareResponse());

    expect($cache->lookupQueryParams)->toBe([])
        ->and($cache->storedPolicy?->queryParams)->toBe([]);
});
