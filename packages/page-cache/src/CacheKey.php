<?php

declare(strict_types=1);

namespace Marko\PageCache;

use Marko\Routing\Http\Request;

readonly class CacheKey
{
    public function __construct(
        public string $method,
        public string $scheme,
        public string $host,
        public string $path,
        public string $query,
    ) {}

    /**
     * Build the key for a request. Only the query parameters named in $queryParams form part of the
     * key. The scheme and host are the visitor's (`Request::scheme()` and `host()`): behind a trusted
     * proxy the ones it forwards, else the server's own, never a forwarded header from an untrusted address.
     * Requests carrying any other parameter never reach the cache (the middleware bypasses them),
     * so arbitrary query strings cannot mint new entries.
     *
     * @param array<string> $queryParams Allowlisted query parameter names (#[Cacheable(query: [...])])
     */
    public static function fromRequest(
        Request $request,
        array $queryParams,
    ): self {
        $scheme = $request->scheme();

        return new self(
            method: $request->method(),
            scheme: $scheme,
            host: self::normalizeHost($request->host() ?? '', $scheme),
            path: $request->path(),
            query: self::buildQuery(array_intersect_key($request->query(), array_flip($queryParams))),
        );
    }

    /**
     * The request host name without its port, lowercased; an empty string when the request carries none.
     */
    public static function hostnameFromRequest(
        Request $request,
    ): string {
        $host = self::normalizeHost($request->host() ?? '', 'http');

        return preg_replace('/:\d+$/', '', $host) ?? $host;
    }

    /**
     * Lowercase a host and drop the port when it is the scheme's default (80 for http, 443 for https).
     */
    public static function normalizeHost(
        string $host,
        string $scheme,
    ): string {
        $host = rtrim(strtolower(trim($host)), '.');
        $defaultPort = $scheme === 'https' ? ':443' : ':80';

        if (str_ends_with($host, $defaultPort)) {
            return substr($host, 0, -strlen($defaultPort));
        }

        return $host;
    }

    public static function normalizeQuery(
        string $rawQuery,
    ): string {
        if ($rawQuery === '') {
            return '';
        }

        parse_str($rawQuery, $queryArray);

        return self::buildQuery($queryArray);
    }

    /**
     * @param array<string, mixed> $queryArray
     */
    private static function buildQuery(
        array $queryArray,
    ): string {
        ksort($queryArray);

        return http_build_query($queryArray, '', '&', PHP_QUERY_RFC3986);
    }

    public function hash(): string
    {
        return hash('xxh128', "$this->method|$this->scheme://$this->host|$this->path|$this->query");
    }
}
