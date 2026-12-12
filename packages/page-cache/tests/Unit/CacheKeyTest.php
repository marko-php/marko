<?php

declare(strict_types=1);

use Marko\PageCache\CacheKey;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\TrustedProxies;
use Marko\Routing\RoutingConfig;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * A request resolved the way the router does it, behind the trusted proxy 10.0.0.1.
 *
 * @param array<string, string> $server
 */
function cacheKeyResolvedRequest(
    array $server,
): Request {
    $config = new FakeConfigRepository([
        'routing.trusted_proxies' => ['10.0.0.1'],
        'routing.trusted_proxy_headers' => 'x-forwarded',
    ]);
    $request = new Request(server: $server);
    $origin = new TrustedProxies(new RoutingConfig($config))->resolve($server);

    return $origin === null ? $request : $request->withForwardedOrigin($origin);
}

it('builds a cache key from method, path, and allowlisted query parameters', function (): void {
    $request = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/products?color=red'],
        query: ['color' => 'red'],
    );

    $key = CacheKey::fromRequest($request, ['color']);

    expect($key->method)->toBe('GET')
        ->and($key->path)->toBe('/products')
        ->and($key->query)->toBe('color=red');
});

it('includes the scheme and host in the cache key', function (): void {
    $request = new Request(server: [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/products',
        'HTTP_HOST' => 'Shop.Example.com',
        'HTTPS' => 'on',
    ]);

    $key = CacheKey::fromRequest($request, []);

    expect($key->scheme)->toBe('https')
        ->and($key->host)->toBe('shop.example.com');
});

it('returns different hashes for the same path on different hosts', function (): void {
    $a = new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/p', 'HTTP_HOST' => 'a.example.com']);
    $b = new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/p', 'HTTP_HOST' => 'b.example.com']);

    expect(CacheKey::fromRequest($a, [])->hash())->not->toBe(CacheKey::fromRequest($b, [])->hash());
});

it('returns different hashes for the same path over http and https', function (): void {
    $http = new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/p', 'HTTP_HOST' => 'example.com']);
    $https = new Request(server: [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/p',
        'HTTP_HOST' => 'example.com',
        'HTTPS' => 'on',
    ]);

    expect(CacheKey::fromRequest($http, [])->hash())->not->toBe(CacheKey::fromRequest($https, [])->hash());
});

it('derives the scheme from server variables and ignores forwarded headers', function (
    array $server,
    string $scheme,
): void {
    $request = new Request(server: ['REQUEST_METHOD' => 'GET', ...$server]);

    expect(CacheKey::fromRequest($request, [])->scheme)->toBe($scheme);
})->with([
    'no https' => [[], 'http'],
    'https on' => [['HTTPS' => 'on'], 'https'],
    'https 1' => [['HTTPS' => '1'], 'https'],
    'https off' => [['HTTPS' => 'off'], 'http'],
    'request scheme' => [['REQUEST_SCHEME' => 'https'], 'https'],
    'forwarded proto' => [['HTTP_X_FORWARDED_PROTO' => 'https'], 'http'],
]);

it('keys a page by the visitor\'s scheme and host behind a trusted proxy', function (): void {
    $request = cacheKeyResolvedRequest([
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/products',
        'REMOTE_ADDR' => '10.0.0.1',
        'HTTP_HOST' => 'app.internal:8080',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => 'Shop.Example.com',
    ]);

    $key = CacheKey::fromRequest($request, []);

    expect($key->scheme)->toBe('https')
        ->and($key->host)->toBe('shop.example.com')
        ->and(CacheKey::hostnameFromRequest($request))->toBe('shop.example.com');
});

it('gives the same key with and without forwarded headers from an untrusted address', function (): void {
    $server = [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/products',
        'REMOTE_ADDR' => '203.0.113.9',
        'HTTP_HOST' => 'shop.example.com',
    ];
    $forged = cacheKeyResolvedRequest([
        ...$server,
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => 'other.example.com',
    ]);

    expect(CacheKey::fromRequest($forged, [])->hash())
        ->toBe(CacheKey::fromRequest(cacheKeyResolvedRequest($server), [])->hash());
});

it('drops only the default port for the scheme when normalizing the host', function (): void {
    expect(CacheKey::normalizeHost('Example.com:80', 'http'))->toBe('example.com')
        ->and(CacheKey::normalizeHost('example.com:443', 'https'))->toBe('example.com')
        ->and(CacheKey::normalizeHost('example.com:8080', 'http'))->toBe('example.com:8080')
        ->and(CacheKey::normalizeHost('example.com:443', 'http'))->toBe('example.com:443');
});

it('falls back to SERVER_NAME when the request has no Host header', function (): void {
    $request = new Request(server: ['REQUEST_METHOD' => 'GET', 'SERVER_NAME' => 'example.com']);

    expect(CacheKey::fromRequest($request, [])->host)->toBe('example.com')
        ->and(CacheKey::hostnameFromRequest(new Request(server: ['HTTP_HOST' => 'Example.com:8080'])))
        ->toBe('example.com');
});

it('normalizes query string to sorted key-value pairs', function (): void {
    $request = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/products?b=2&a=1'],
        query: ['b' => '2', 'a' => '1'],
    );

    $key = CacheKey::fromRequest($request, ['a', 'b']);

    expect($key->query)->toBe('a=1&b=2');
});

it('produces an empty query for requests without query parameters', function (): void {
    $request = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/products'],
        query: [],
    );

    $key = CacheKey::fromRequest($request, []);

    expect($key->query)->toBe('');
});

it('returns different hashes for different methods on the same path', function (): void {
    $getRequest = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/products'],
        query: [],
    );

    $postRequest = new Request(
        server: ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/products'],
        query: [],
    );

    $getKey = CacheKey::fromRequest($getRequest, []);
    $postKey = CacheKey::fromRequest($postRequest, []);

    expect($getKey->hash())->not->toBe($postKey->hash());
});

it('exposes a public static normalizeQuery helper that sorts query parameters by key', function (): void {
    $normalized = CacheKey::normalizeQuery('b=2&a=1');

    expect($normalized)->toBe('a=1&b=2');
});

it('returns an empty string from normalizeQuery when given an empty string', function (): void {
    expect(CacheKey::normalizeQuery(''))->toBe('');
});

it('normalizes both plus-encoded and percent-encoded spaces to RFC3986 percent-encoding', function (): void {
    $normalized = CacheKey::normalizeQuery('b=hello+world&a=foo%20bar');

    expect($normalized)->toBe('a=foo%20bar&b=hello%20world');
});

it('returns the same hash for two equivalent keys with different query orderings', function (): void {
    $request1 = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/products?b=2&a=1'],
        query: ['b' => '2', 'a' => '1'],
    );

    $request2 = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/products?a=1&b=2'],
        query: ['a' => '1', 'b' => '2'],
    );

    $key1 = CacheKey::fromRequest($request1, ['a', 'b']);
    $key2 = CacheKey::fromRequest($request2, ['a', 'b']);

    expect($key1->hash())->toBe($key2->hash());
});

it(
    'produces the same cache key hash for a URL with a space whether stored from a request or normalized for purge',
    function (): void {
        $request = new Request(
            server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/search?q=hello+world'],
            query: ['q' => 'hello world'],
        );

        $storedKey = CacheKey::fromRequest($request, ['q']);
        $purgeQuery = CacheKey::normalizeQuery('q=hello+world');
        $purgeKey = new CacheKey(method: 'GET', scheme: 'http', host: '', path: '/search', query: $purgeQuery);

        expect($storedKey->hash())->toBe($purgeKey->hash());
    },
);

it(
    'produces the same cache key hash for a URL with a literal plus whether stored or normalized for purge',
    function (): void {
        $request = new Request(
            server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/search?q=a%2Bb'],
            query: ['q' => 'a+b'],
        );

        $storedKey = CacheKey::fromRequest($request, ['q']);
        $purgeQuery = CacheKey::normalizeQuery('q=a%2Bb');
        $purgeKey = new CacheKey(method: 'GET', scheme: 'http', host: '', path: '/search', query: $purgeQuery);

        expect($storedKey->hash())->toBe($purgeKey->hash());
    },
);

it('normalizes an empty query to an empty string in both store and purge paths', function (): void {
    $request = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/page'],
        query: [],
    );

    $storedKey = CacheKey::fromRequest($request, []);
    $purgeQuery = CacheKey::normalizeQuery('');

    expect($storedKey->query)->toBe('')
        ->and($purgeQuery)->toBe('');
});

it('produces matching hashes for a multi-parameter query across store and purge', function (): void {
    $request = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/search?z=3&a=hello+world&m=foo%20bar'],
        query: ['z' => '3', 'a' => 'hello world', 'm' => 'foo bar'],
    );

    $storedKey = CacheKey::fromRequest($request, ['z', 'a', 'm']);
    $purgeQuery = CacheKey::normalizeQuery('z=3&a=hello+world&m=foo%20bar');
    $purgeKey = new CacheKey(method: 'GET', scheme: 'http', host: '', path: '/search', query: $purgeQuery);

    expect($storedKey->hash())->toBe($purgeKey->hash());
});

it('sorts query parameters so key ordering does not affect the hash', function (): void {
    $request1 = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/page?z=3&a=1&m=2'],
        query: ['z' => '3', 'a' => '1', 'm' => '2'],
    );

    $request2 = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/page?m=2&z=3&a=1'],
        query: ['m' => '2', 'z' => '3', 'a' => '1'],
    );

    $normalizedForward = CacheKey::normalizeQuery('z=3&a=1&m=2');
    $normalizedReverse = CacheKey::normalizeQuery('a=1&m=2&z=3');

    expect(CacheKey::fromRequest($request1, ['z', 'a', 'm'])->hash())->toBe(
        CacheKey::fromRequest($request2, ['z', 'a', 'm'])->hash(),
    )
        ->and($normalizedForward)->toBe($normalizedReverse)
        ->and($normalizedForward)->toBe('a=1&m=2&z=3');
});

it('ignores query parameters that are not in the allowlist', function (): void {
    $request = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/blog?page=2&x=1&utm_source=mail'],
        query: ['page' => '2', 'x' => '1', 'utm_source' => 'mail'],
    );

    expect(CacheKey::fromRequest($request, ['page'])->query)->toBe('page=2')
        ->and(CacheKey::fromRequest($request, [])->query)->toBe('');
});

it('returns the same hash for requests that differ only in unlisted query parameters', function (): void {
    $a = new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/blog'], query: ['x' => '1']);
    $b = new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/blog'], query: ['x' => '1000000']);

    expect(CacheKey::fromRequest($a, [])->hash())->toBe(CacheKey::fromRequest($b, [])->hash());
});
