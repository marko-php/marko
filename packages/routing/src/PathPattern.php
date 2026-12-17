<?php

declare(strict_types=1);

namespace Marko\Routing;

/**
 * Matches a request path against a pattern where `*` stands for any characters,
 * slashes included. The leading slash is ignored on both sides.
 */
readonly class PathPattern
{
    public static function matches(
        string $pattern,
        string $path,
    ): bool {
        $regex = '#^' . str_replace('\*', '.*', preg_quote(ltrim($pattern, '/'), '#')) . '$#';

        return preg_match($regex, ltrim($path, '/')) === 1;
    }
}
