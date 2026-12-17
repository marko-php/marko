<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    // Base URL for absolute URLs from UrlGeneratorInterface::route(..., absolute: true),
    // e.g. https://example.com. Must start with http:// or https:// and have no query or fragment;
    // anything else throws. Never derived from the request's Host header.
    'url' => Env::string('APP_URL', ''),

    // Signed URLs (UrlSignerInterface, ValidSignatureMiddleware).
    'signing' => [
        // HMAC key for signed URLs, at least 32 bytes. Required: signing or validating with an
        // empty key throws. Generate one with: marko routing:signing-key --write
        // Use a dedicated key; do not reuse ENCRYPTION_KEY.
        'key' => Env::string('URL_SIGNING_KEY', ''),
        // Retired keys (comma-separated in the env) that still validate links signed before a
        // rotation. New signatures always use 'key'. Remove a key once its links have expired.
        'previous_keys' => Env::list('URL_SIGNING_PREVIOUS_KEYS', []),
        // Query parameters left out of the signature, so links still validate when an email
        // client or tracker appends them, e.g. ['utm_source', 'utm_medium', 'fbclid'].
        'ignored_parameters' => [],
    ],

    // Hand FileResponse files to the web server instead of streaming them from PHP.
    // Off by default and never auto-detected; only applies to LocalFileSource files.
    'file_offload' => [
        // 'X-Sendfile' (Apache mod_xsendfile, lighttpd), 'X-Accel-Redirect' (nginx), or '' (off).
        'header' => Env::string('ROUTING_FILE_OFFLOAD_HEADER', ''),
        // Local path prefix => server path prefix, e.g. ['/var/www/storage/videos/' => '/protected-videos/'].
        // Empty sends the local path unchanged (X-Sendfile); required for X-Accel-Redirect.
        'prefix_map' => [],
    ],

    // Proxies in front of the app whose forwarded headers are believed: addresses and ranges,
    // e.g. ['10.0.0.1', '172.16.0.0/12', 'fd00::/8'] (ROUTING_TRUSTED_PROXIES, comma-separated).
    // Empty by default: the request is then exactly what the web server saw. '*' trusts whoever
    // connects, and is safe only when the app cannot be reached except through the proxy. The
    // proxy must set or remove every header of the chosen family below: a header it passes
    // through comes from the visitor.
    'trusted_proxies' => Env::list('ROUTING_TRUSTED_PROXIES', []),

    // The header family that counts: 'x-forwarded' (X-Forwarded-For, -Proto and -Host) or 'forwarded'.
    'trusted_proxy_headers' => Env::string('ROUTING_TRUSTED_PROXY_HEADERS', 'x-forwarded'),

    // Classes that implement Marko\Errors\Contracts\ErrorReporterInterface, called in order for
    // every unexpected exception that nothing handles during a request. Needs marko/errors. A report
    // carries the request's method, path and route, never the query string. A path such as
    // /reset/{token} can itself hold a secret: check it before you send it to another service.
    // A map from a name to a class, so the entries of packages and of your app merge: a list
    // would replace the entries of installed packages, and throws. This module sets no default
    // for the key, because an empty one would wipe the entry of a package merged before it.
    // Use the name to replace an entry of a package, or new RemoveKey() to drop it; an empty
    // array in your own config/routing.php means no reporters at all.
    //
    // 'error_reporters' => ['my-reporter' => MyReporter::class],
];
