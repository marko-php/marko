<?php

declare(strict_types=1);

namespace Marko\AdminAuth;

/**
 * The one rule that decides whether a granted permission key, possibly a wildcard, covers a requested key.
 */
class PermissionPattern
{
    public static function matches(
        string $pattern,
        string $permissionKey,
    ): bool {
        if ($pattern === '*') {
            return true;
        }

        if (!str_contains($pattern, '*')) {
            return $pattern === $permissionKey;
        }

        $regex = '/^' . str_replace('\\*', '.*', preg_quote($pattern, '/')) . '$/';

        return (bool) preg_match($regex, $permissionKey);
    }
}
