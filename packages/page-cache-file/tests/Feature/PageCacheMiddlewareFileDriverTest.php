<?php

declare(strict_types=1);

use Marko\Core\Container\ContainerInterface;
use Marko\PageCache\Attributes\Cacheable;
use Marko\PageCache\CacheabilityChecker;
use Marko\PageCache\Config\PageCacheConfig;
use Marko\PageCache\Middleware\PageCacheMiddleware;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\MatchedRoute;
use Marko\Routing\RouteDefinition;
use Marko\Routing\RouteMatcherInterface;
use Marko\Testing\Fake\FakeConfigRepository;

require_once __DIR__ . '/../helpers.php';

class FileDriverMiddlewareController
{
    #[Cacheable(ttlSeconds: 600)]
    public function page(): void {}
}

function makeFileDriverMiddleware(
    string $tmpDir,
): PageCacheMiddleware {
    $matcher = new class () implements RouteMatcherInterface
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
            return new MatchedRoute(new RouteDefinition(
                method: $method,
                path: $path,
                controller: FileDriverMiddlewareController::class,
                action: 'page',
            ));
        }
    };

    $checker = new CacheabilityChecker($matcher, new PageCacheConfig(new FakeConfigRepository([
        'page-cache.cacheable_methods' => ['GET'],
        'page-cache.cacheable_status_codes' => [200],
        'page-cache.bypass_cookies' => ['marko_session'],
        'page-cache.trusted_hosts' => [],
    ])));

    $container = new class () implements ContainerInterface
    {
        public function get(
            string $id,
        ): mixed {
            return new $id();
        }

        public function has(
            string $id,
        ): bool {
            return class_exists($id);
        }

        public function bind(
            string $interface,
            string|Closure $implementation,
        ): void {}

        public function singleton(
            string $id,
        ): void {}

        public function instance(
            string $id,
            object $instance,
        ): void {}

        public function call(
            Closure $callable,
            array $arguments = [],
        ): mixed {
            return $callable(...$arguments);
        }

        public function resolvedInstances(
            ?string $interface = null,
        ): array {
            return [];
        }
    };

    return new PageCacheMiddleware(createPageCacheFileDriver($tmpDir), $checker, $container);
}

/**
 * Mirrors the response shapes of marko/inertia: JSON for X-Inertia requests, HTML otherwise, both varying on X-Inertia.
 */
function inertiaShapedHandler(): Closure
{
    return fn (Request $request): Response => $request->header('X-Inertia') !== null
        ? new Response(
            body: '{"component":"Page"}',
            headers: ['Content-Type' => 'application/json', 'Vary' => 'X-Inertia', 'X-Inertia' => 'true'],
        )
        : new Response(
            body: '<html>page</html>',
            headers: ['Content-Type' => 'text/html', 'Vary' => 'X-Inertia'],
        );
}

function fileDriverRequest(
    string $uri = '/page',
    array $query = [],
    array $headers = [],
): Request {
    return new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri, ...$headers], query: $query);
}

beforeEach(function (): void {
    $this->tmpDir = sys_get_temp_dir() . '/marko-page-cache-mw-' . bin2hex(random_bytes(8));
    mkdir($this->tmpDir, 0755, true);
});

afterEach(function (): void {
    cleanupPageCacheDir($this->tmpDir);
});

it('does not serve an Inertia JSON response to a later plain request for the same page', function (): void {
    $middleware = makeFileDriverMiddleware($this->tmpDir);

    $middleware->handle(fileDriverRequest(headers: ['HTTP_X_INERTIA' => 'true']), inertiaShapedHandler());
    $plain = $middleware->handle(fileDriverRequest(), inertiaShapedHandler());

    expect($plain->body())->toBe('<html>page</html>');
});

it('does not serve a cached HTML page to a later X-Inertia request', function (): void {
    $middleware = makeFileDriverMiddleware($this->tmpDir);

    $middleware->handle(fileDriverRequest(), inertiaShapedHandler());
    $inertia = $middleware->handle(fileDriverRequest(headers: ['HTTP_X_INERTIA' => 'true']), inertiaShapedHandler());

    expect($inertia->body())->toBe('{"component":"Page"}');
});

it('does not store a response built from an undeclared query parameter under the bare path', function (): void {
    $middleware = makeFileDriverMiddleware($this->tmpDir);
    $reflect = fn (Request $request): Response => new Response(body: 'page for ' . $request->server('REQUEST_URI'));

    $middleware->handle(fileDriverRequest('/page?evil=1', ['evil' => '1']), $reflect);
    $bare = $middleware->handle(fileDriverRequest(), $reflect);

    expect($bare->body())->toBe('page for /page');
});

it('creates no cache entry or variant marker for non-canonical spellings', function (string $uri): void {
    $middleware = makeFileDriverMiddleware($this->tmpDir);
    $handler = fn (Request $request): Response => new Response(body: 'page');

    $middleware->handle(fileDriverRequest($uri), $handler);
    $middleware->handle(fileDriverRequest($uri), $handler);

    expect(glob($this->tmpDir . '/pages/*') ?: [])->toBeEmpty()
        ->and(glob($this->tmpDir . '/variants/*') ?: [])->toBeEmpty();
})->with(['/about/', '/about//', '/blog/my%2Dpost', '/blog/caf%c3%a9', '/docs/a%2Fb']);

it('still caches the canonical spelling of a path', function (): void {
    $middleware = makeFileDriverMiddleware($this->tmpDir);
    $calls = 0;
    $handler = function (Request $request) use (&$calls): Response {
        $calls++;

        return new Response(body: 'page');
    };

    $middleware->handle(fileDriverRequest('/blog/caf%C3%A9'), $handler);
    $middleware->handle(fileDriverRequest('/blog/caf%C3%A9'), $handler);

    expect($calls)->toBe(1)
        ->and(glob($this->tmpDir . '/pages/*') ?: [])->toHaveCount(1);
});

it('still caches an Inertia HTML page for plain requests', function (): void {
    $middleware = makeFileDriverMiddleware($this->tmpDir);
    $calls = 0;
    $handler = function (Request $request) use (&$calls): Response {
        $calls++;

        return inertiaShapedHandler()($request);
    };

    $middleware->handle(fileDriverRequest(), $handler);
    $second = $middleware->handle(fileDriverRequest(), $handler);

    expect($second->body())->toBe('<html>page</html>')
        ->and($calls)->toBe(1);
});
