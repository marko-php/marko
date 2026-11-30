<?php

declare(strict_types=1);

namespace Marko\Debugbar\Exceptions;

use Marko\Core\Exceptions\MarkoException;

class DebugbarConfigException extends MarkoException
{
    public static function malformedWildcardHost(
        string $entry,
    ): self {
        return new self(
            message: "Malformed wildcard host '$entry' in debugbar.route.allowed_hosts",
            context: 'While checking the Host header of a loopback client',
            suggestion: "Use a single leading wildcard followed by a domain, such as '*.test', or list an exact hostname without '*'",
        );
    }
}
