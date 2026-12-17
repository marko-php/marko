<?php

declare(strict_types=1);

namespace Marko\Core\Support;

use Uri\Rfc3986\Uri;

/**
 * Reads a URL with the strict RFC 3986 parser, while still accepting the
 * URLs PHP apps use every day, such as `/search?filter[a]=1`.
 *
 * `Uri::parse()` refuses a raw `[` in a query. This helper leaves the scheme
 * and authority byte for byte as written (so a backslash, space or non-ASCII
 * byte in the host is still refused) and percent-encodes only the bytes that
 * RFC 3986 does not allow in the path, query and fragment. The authority ends
 * at the first `/`, `?` or `#`, so nothing after that point can change the
 * host. Control characters are never encoded, so the parser refuses them.
 *
 * The result is for reading components. Callers keep using the original
 * string as the URL and never rebuild one with `toString()` or
 * `toRawString()`, because both rewrite IPv6 hosts. `origin()` is the one
 * place this helper builds a string: `scheme://host[:port]` in lower case,
 * without user info and without the default port of http or https.
 *
 * `read()` refuses a port written with more than five digits or above 65535.
 * It does not check the host name or that a scheme is present; callers do.
 *
 *     $host = UriReader::read($url)?->getRawHost();
 */
class UriReader
{
    private const array DEFAULT_PORTS = [
        'http' => 80,
        'https' => 443,
    ];

    private const string AUTHORITY_PATTERN = '/\A(?:[A-Za-z][A-Za-z0-9+.\-]*:)?\/\/[^\/?#]*/';

    private const string PORT_PATTERN = '/:(\d*)\z/';

    private const string UNSAFE_PATTERN = '/%(?![0-9A-Fa-f]{2})|[ "<>\[\]\\\\^`{|}\x80-\xFF]/';

    public static function read(
        string $url,
    ): ?Uri {
        $prefix = preg_match(self::AUTHORITY_PATTERN, $url, $matches) === 1 ? $matches[0] : '';

        if (!self::hasReadablePort($prefix)) {
            return null;
        }

        $encoded = preg_replace_callback(
            self::UNSAFE_PATTERN,
            fn (array $match): string => rawurlencode($match[0]),
            substr($url, strlen($prefix)),
        );

        return Uri::parse($prefix . $encoded);
    }

    /**
     * The origin of a URL (`scheme://host[:port]`), with the scheme and host in lower case
     * and without the default port of http or https. Null when the URL cannot be read, or
     * has no scheme or no host.
     */
    public static function origin(
        string $url,
    ): ?string {
        $uri = self::read($url);
        $scheme = $uri?->getScheme();
        $host = $uri?->getHost();

        if (
            $scheme === null
            || $host === null
            || $host === ''
        ) {
            return null;
        }

        $port = $uri->getPort();

        return ($port === null || $port === (self::DEFAULT_PORTS[$scheme] ?? null))
            ? $scheme . '://' . $host
            : $scheme . '://' . $host . ':' . $port;
    }

    private static function hasReadablePort(
        string $prefix,
    ): bool {
        if (preg_match(self::PORT_PATTERN, $prefix, $port) !== 1) {
            return true;
        }

        return strlen($port[1]) <= 5
            && (int) $port[1] <= 65535;
    }
}
