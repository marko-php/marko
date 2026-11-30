<?php

declare(strict_types=1);

namespace Marko\PageCache;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\PageCache\Attributes\Cacheable;
use Marko\PageCache\Config\PageCacheConfig;
use Marko\PageCache\Exceptions\PageCacheException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Http\StreamedResponseInterface;
use Marko\Routing\RouteMatcherInterface;
use ReflectionException;
use ReflectionMethod;

readonly class CacheabilityChecker
{
    public function __construct(
        private RouteMatcherInterface $routeMatcher,
        private PageCacheConfig $config,
    ) {}

    /**
     * Whether the request may be served from, or stored in, the page cache.
     *
     * Requests carrying credentials (an Authorization header, the session cookie or any configured
     * bypass cookie) are never cacheable: the page cache runs before route middleware, so a cached
     * page would otherwise be served without auth and one user's page could be stored for everyone.
     * Requests from an untrusted host or with a non-canonical path bypass the cache as well.
     *
     * @throws ConfigNotFoundException
     */
    public function isRequestCacheable(
        Request $request,
    ): bool {
        if (!in_array($request->method(), $this->config->cacheableMethods(), true)) {
            return false;
        }

        if (
            $this->hasCredentials($request)
            || $this->hasBypassCookie($request)
        ) {
            return false;
        }

        return $this->isTrustedHost($request)
            && $this->isCanonicalPath($request->path());
    }

    /**
     * @throws ConfigNotFoundException
     */
    public function isResponseCacheable(
        Response $response,
    ): bool {
        // A streamed body is written by sendBody(), never held in body(): caching it would store ''.
        if ($response instanceof StreamedResponseInterface) {
            return false;
        }

        if (!in_array($response->statusCode(), $this->config->cacheableStatusCodes(), true)) {
            return false;
        }

        if ($response->cookies() !== []) {
            return false;
        }

        if ($this->getHeader($response, 'set-cookie') !== null) {
            return false;
        }

        $cacheControl = $this->getHeader($response, 'cache-control');

        if ($cacheControl !== null) {
            $directives = $this->parseDirectives($cacheControl);

            if (
                in_array('no-store', $directives, true)
                || in_array('private', $directives, true)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether every query parameter of the request is declared in the action's #[Cacheable] allowlist.
     *
     * The cache key drops undeclared parameters but the controller still sees them, so a request
     * carrying any must bypass the cache entirely. So must a request whose raw query string holds a
     * pair that yields no parameter name (an empty pair from a bare `?` or `&&`, or `=value`).
     */
    public function hasOnlyDeclaredQuery(
        Request $request,
        Cacheable $cacheable,
    ): bool {
        return $this->areAllDeclared(array_keys($request->query()), $cacheable)
            && $this->hasOnlyDeclaredRawQuery($request, $cacheable);
    }

    /**
     * Whether the response may be stored for, or served to, this request without mixing variants.
     *
     * The cache key ignores headers, so a response that varies on a header the request carries is
     * never stored for it, and a cached response is never served to a request carrying such a header.
     * Only the default variant (a request carrying none of the varied headers) is ever cached.
     * Accept-Encoding is exempt, and `Vary: *` is never compatible.
     */
    public function isVaryCompatible(
        Request $request,
        Response $response,
    ): bool {
        $vary = $this->getHeader($response, 'vary');

        if ($vary === null) {
            return true;
        }

        $names = array_filter(
            array_map(fn (string $name): string => strtolower(trim($name)), explode(',', $vary)),
            fn (string $name): bool => $name !== '',
        );

        return !in_array('*', $names, true)
            && !array_any(
                $names,
                fn (string $name): bool => $name !== 'accept-encoding'
                    && $request->header($name) !== null,
            );
    }

    /**
     * @throws PageCacheException
     */
    public function getRouteAttribute(
        Request $request,
    ): ?Cacheable {
        $matched = $this->routeMatcher->match($request->method(), $request->path());

        if ($matched === null) {
            return null;
        }

        try {
            $method = new ReflectionMethod($matched->route->controller, $matched->route->action);
            $attributes = $method->getAttributes(Cacheable::class);

            if ($attributes === []) {
                return null;
            }

            return $attributes[0]->newInstance();
        } catch (ReflectionException) {
            return null;
        }
    }

    /**
     * Parse each raw query pair on its own, with PHP's own parser, so a pair PHP drops from $_GET
     * (empty or whitespace name, past max_input_vars) is still seen: raw REQUEST_URI can reach the page.
     */
    private function hasOnlyDeclaredRawQuery(
        Request $request,
        Cacheable $cacheable,
    ): bool {
        $uri = $request->server('REQUEST_URI') ?? '/';
        $position = strpos($uri, '?');

        if ($position === false) {
            return true;
        }

        return array_all(
            explode('&', substr($uri, $position + 1)),
            function (string $pair) use ($cacheable): bool {
                parse_str($pair, $parsed);

                return $parsed !== []
                    && $this->areAllDeclared(array_keys($parsed), $cacheable);
            },
        );
    }

    /**
     * @param array<int|string> $names
     */
    private function areAllDeclared(
        array $names,
        Cacheable $cacheable,
    ): bool {
        return array_all(
            $names,
            fn (int|string $name): bool => in_array((string) $name, $cacheable->query, true),
        );
    }

    /**
     * Whether the path is in canonical form: no trailing slash, no empty segment, no encoded slash,
     * and every segment percent-encoded exactly as canonicalSegment() would encode it.
     */
    private function isCanonicalPath(
        string $path,
    ): bool {
        if ($path === '/') {
            return true;
        }

        return !str_ends_with($path, '/')
            && !str_contains($path, '//')
            && !str_contains(strtolower($path), '%2f')
            && array_all(
                explode('/', substr($path, 1)),
                fn (string $segment): bool => $segment === $this->canonicalSegment($segment),
            );
    }

    /**
     * Decode the segment, then re-encode every byte outside RFC 3986 pchar with uppercase hex.
     */
    private function canonicalSegment(
        string $segment,
    ): string {
        return preg_replace_callback(
            "/[^A-Za-z0-9\\-._~!$&'()*+,;=:@]/",
            fn (array $match): string => sprintf('%%%02X', ord($match[0])),
            rawurldecode($segment),
        );
    }

    private function hasCredentials(
        Request $request,
    ): bool {
        return $request->header('Authorization') !== null
            || $request->server('REDIRECT_HTTP_AUTHORIZATION') !== null
            || $request->server('PHP_AUTH_USER') !== null
            || $request->server('PHP_AUTH_DIGEST') !== null;
    }

    /**
     * @throws ConfigNotFoundException
     */
    private function hasBypassCookie(
        Request $request,
    ): bool {
        $cookieNames = array_map(strval(...), array_keys($request->cookie()));

        if ($cookieNames === []) {
            return false;
        }

        $patterns = $this->config->bypassCookies();

        return array_any(
            $cookieNames,
            fn (string $name): bool => array_any(
                $patterns,
                fn (string $pattern): bool => fnmatch($pattern, $name),
            ),
        );
    }

    /**
     * @throws ConfigNotFoundException
     */
    private function isTrustedHost(
        Request $request,
    ): bool {
        $trustedHosts = $this->config->trustedHosts();

        if ($trustedHosts === []) {
            return true;
        }

        $host = CacheKey::hostnameFromRequest($request);

        return $host !== ''
            && array_any(
                $trustedHosts,
                fn (string $pattern): bool => fnmatch($pattern, $host),
            );
    }

    /**
     * @return array<string>
     */
    private function parseDirectives(
        string $header,
    ): array {
        return array_map(
            fn (string $token): string => strtolower(trim(explode('=', $token)[0])),
            explode(',', $header),
        );
    }

    private function getHeader(
        Response $response,
        string $name,
    ): ?string {
        $name = strtolower($name);

        return array_find(
            $response->headers(),
            fn (string $value, string $key): bool => strtolower($key) === $name,
        );
    }
}
