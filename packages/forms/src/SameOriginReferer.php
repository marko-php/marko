<?php

declare(strict_types=1);

namespace Marko\Forms;

use Marko\Routing\Http\Request;
use Uri\WhatWg\Url;

/**
 * Tells whether a request's Referer has the request's own origin, and where it
 * points. Shared by the responders that redirect a failed post back to its form.
 */
readonly class SameOriginReferer
{
    private const array DEFAULT_PORTS = [80, 443];

    /**
     * The path and query of a same-origin Referer, else null.
     */
    public function path(
        Request $request,
    ): ?string {
        $referer = Url::parse($request->header('Referer') ?? '');
        // host() falls back to SERVER_NAME, which this check never did: no Host header means no match.
        $requestAuthority = $this->requestAuthority(
            $request->header('Host') === null ? null : $request->host(),
        );

        if (
            $referer === null
            || $requestAuthority === null
            || !in_array($referer->getScheme(), ['http', 'https'], true)
            || $this->authority($referer) !== $requestAuthority
        ) {
            return null;
        }

        // Collapse leading slashes: '//evil.example' in the path would be a protocol-relative URL
        $path = '/' . ltrim($referer->getPath(), '/\\');
        $query = $referer->getQuery();

        return $query === null ? $path : "$path?$query";
    }

    /**
     * The authority of the request's host (the visitor's, behind a trusted proxy),
     * or null when it is missing or holds more than a host and an optional port.
     */
    private function requestAuthority(
        ?string $host,
    ): ?string {
        $parsed = $host === null ? null : Url::parse("http://$host");

        if (
            $parsed === null
            || $parsed->getUsername() !== null
            || $parsed->getPassword() !== null
            || $parsed->getPath() !== '/'
            || $parsed->getQuery() !== null
            || $parsed->getFragment() !== null
        ) {
            return null;
        }

        return $this->authority($parsed);
    }

    /**
     * Host and port, with the default HTTP/HTTPS ports left out. The scheme is
     * not compared: behind a TLS-terminating proxy the application often sees
     * http while the browser's Referer says https.
     */
    private function authority(
        Url $url,
    ): ?string {
        $host = $url->getAsciiHost();
        $port = $url->getPort();

        if (
            $host === null
            || $host === ''
        ) {
            return null;
        }

        return ($port === null || in_array($port, self::DEFAULT_PORTS, true))
            ? $host
            : "$host:$port";
    }
}
