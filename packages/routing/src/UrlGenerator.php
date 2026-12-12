<?php

declare(strict_types=1);

namespace Marko\Routing;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Routing\Exceptions\UrlGenerationException;
use Uri\InvalidUriException;
use Uri\Rfc3986\UriBuilder;
use Uri\WhatWg\Url;

readonly class UrlGenerator implements UrlGeneratorInterface
{
    private const int MAX_SUGGESTION_DISTANCE = 3;

    private const string PROBE_BASE = 'https://localhost/';

    public function __construct(
        private RouteCollection $routeCollection,
        private RoutingConfig $routingConfig,
    ) {}

    /**
     * @param array<string, mixed> $parameters
     * @throws UrlGenerationException|ConfigNotFoundException
     */
    public function route(
        string $name,
        array $parameters = [],
        bool $absolute = false,
    ): string {
        $route = $this->routeCollection->named($name)
            ?? throw UrlGenerationException::unknownRoute($name, $this->similarNames($name));

        $replacements = [];

        foreach ($route->parameters as $parameter) {
            $value = $this->pathValue($route, $name, $parameter, $parameters[$parameter] ?? null);
            $replacements[$route->placeholders[$parameter]] = $parameter === $route->catchAll
                ? implode('/', array_map(rawurlencode(...), explode('/', $value)))
                : rawurlencode($value);
            unset($parameters[$parameter]);
        }

        $query = $parameters === []
            ? ''
            : http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        $url = $this->buildPathAndQuery(
            $name,
            $route->path,
            strtr($route->path, $replacements),
            $query === '' ? null : $query,
        );

        return $absolute ? $this->baseUrl($name) . $url : $url;
    }

    /**
     * @throws UrlGenerationException
     */
    private function buildPathAndQuery(
        string $name,
        string $routePath,
        string $path,
        ?string $query,
    ): string {
        try {
            return new UriBuilder()->setPath($path)->setQuery($query)->build()->toRawString();
        } catch (InvalidUriException $exception) {
            // Two kinds of refused text. A browser sends [ ] | or a stray % as written, so
            // the route works today and keeps its exact bytes. Anything a browser rewrites
            // (space, non-ASCII, ^, #, a leading //) can never match the raw route.
            if ($this->browserSendsAsWritten($path)) {
                return $query === null ? $path : $path . '?' . $query;
            }

            throw UrlGenerationException::invalidRoutePath($name, $routePath, $exception);
        }
    }

    private function browserSendsAsWritten(
        string $path,
    ): bool {
        $base = new Url(self::PROBE_BASE);
        $parsed = Url::parse($path, $base);

        return $parsed !== null
            && $parsed->getAsciiHost() === $base->getAsciiHost()
            && $parsed->getPath() === $path;
    }

    /**
     * @throws UrlGenerationException
     */
    private function pathValue(
        RouteDefinition $route,
        string $name,
        string $parameter,
        mixed $value,
    ): string {
        if (
            $value !== null
            && !is_scalar($value)
        ) {
            throw UrlGenerationException::invalidParameterType($name, $parameter, get_debug_type($value));
        }

        $string = match (true) {
            $value === true => '1',
            $value === false => '0',
            default => (string) $value,
        };

        if ($parameter === $route->catchAll) {
            $string = trim($string, '/');
        }

        if ($string === '') {
            throw UrlGenerationException::missingParameter($name, $parameter, $route->path);
        }

        if (!$route->acceptsValue($parameter, $string)) {
            throw UrlGenerationException::unsafeParameterValue(
                $name,
                $parameter,
                $string,
                $parameter === $route->catchAll,
            );
        }

        if (!$route->satisfiesConstraint($parameter, $string)) {
            throw UrlGenerationException::constraintViolation(
                $name,
                $parameter,
                $string,
                $route->constraints[$parameter],
            );
        }

        return $string;
    }

    /**
     * @throws UrlGenerationException|ConfigNotFoundException
     */
    private function baseUrl(
        string $name,
    ): string {
        $baseUrl = rtrim($this->routingConfig->url(), '/');

        if ($baseUrl === '') {
            throw UrlGenerationException::missingBaseUrl($name);
        }

        return $baseUrl;
    }

    /**
     * @return array<int, string>
     */
    private function similarNames(
        string $name,
    ): array {
        return array_values(array_filter(
            $this->routeCollection->names(),
            fn (string $candidate): bool => levenshtein($name, $candidate) <= self::MAX_SUGGESTION_DISTANCE,
        ));
    }
}
