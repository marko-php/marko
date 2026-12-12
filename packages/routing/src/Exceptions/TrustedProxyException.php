<?php

declare(strict_types=1);

namespace Marko\Routing\Exceptions;

use Marko\Core\Exceptions\MarkoException;

/**
 * The trusted proxy setting (`routing.trusted_proxies`, `routing.trusted_proxy_headers`) is wrong.
 */
class TrustedProxyException extends MarkoException
{
    public static function invalidEntry(
        string $entry,
    ): self {
        return new self(
            message: "Invalid routing.trusted_proxies entry: '$entry'",
            context: 'Every entry must be an IP address, an address range such as 10.0.0.0/8, or *. '
                . 'A wrong entry would silently never match.',
            suggestion: 'Use an address (10.0.0.1), a range with a prefix length of 1 or more (10.0.0.0/8), '
                . 'or * to trust whoever connects when the app cannot be reached except through the proxy. '
                . 'A range with prefix length 0 trusts every address: use * for that.',
        );
    }

    public static function invalidHeaders(
        string $value,
    ): self {
        return new self(
            message: "Invalid routing.trusted_proxy_headers value: '$value'",
            context: 'Only one header family counts at a time.',
            suggestion: "Set routing.trusted_proxy_headers (ROUTING_TRUSTED_PROXY_HEADERS) to 'x-forwarded' "
                . "or 'forwarded'.",
        );
    }

    public static function movedKey(
        string $oldKey,
    ): self {
        return new self(
            message: "$oldKey has moved to routing.trusted_proxies",
            context: 'One trusted proxy setting now covers every package.',
            suggestion: 'Move the list to routing.trusted_proxies (or ROUTING_TRUSTED_PROXIES, comma-separated) '
                . "and delete $oldKey.",
        );
    }
}
