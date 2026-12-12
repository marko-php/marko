<?php

declare(strict_types=1);

namespace Marko\Routing;

use Uri\InvalidUriException;
use Uri\Rfc3986\UriBuilder;
use Uri\WhatWg\Url;

/**
 * Decides which static paths a route may have, and writes them as a URL path.
 *
 * A path is accepted when RFC 3986 allows it, or when a browser sends it as
 * written. Anything a browser rewrites (space, non-ASCII, ^, #, a leading //)
 * can never match the raw route, so it is refused.
 */
class UrlPath
{
    private const string PROBE_BASE = 'https://localhost/';

    /**
     * The path, with the query when given, as it appears in a URL.
     *
     * A browser sends [ ] | or a stray % as written, so a route with them works
     * today and keeps its exact bytes.
     *
     * @throws InvalidUriException When the path is refused
     */
    public static function build(
        string $path,
        ?string $query = null,
    ): string {
        try {
            return new UriBuilder()->setPath($path)->setQuery($query)->build()->toRawString();
        } catch (InvalidUriException $exception) {
            if (self::browserSendsAsWritten($path)) {
                return $query === null ? $path : $path . '?' . $query;
            }

            throw $exception;
        }
    }

    private static function browserSendsAsWritten(
        string $path,
    ): bool {
        $base = new Url(self::PROBE_BASE);
        $parsed = Url::parse($path, $base);

        return $parsed !== null
            && $parsed->getAsciiHost() === $base->getAsciiHost()
            && $parsed->getPath() === $path;
    }
}
