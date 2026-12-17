<?php

declare(strict_types=1);

namespace Marko\Cache\Exceptions;

use Marko\Cache\Contracts\LockStoreInterface;

class InvalidKeyException extends CacheException
{
    public static function forKey(
        string $key,
    ): self {
        $prefix = LockStoreInterface::KEY_PREFIX;

        return new self(
            message: "Invalid cache key: '$key'",
            context: "Locks are stored under the '$prefix' prefix, so no cache key may start with it",
            suggestion: "Use another prefix for the key, such as 'locks:'",
        );
    }

    public static function emptyKey(): self
    {
        return new self(
            message: 'Cache key cannot be empty',
            context: 'An empty string was provided as cache key',
            suggestion: 'Provide a non-empty string as the cache key',
        );
    }

    /**
     * Check if a key is valid: any non-empty string that does not start with
     * the prefix the lock stores use.
     */
    public static function isValidKey(
        string $key,
    ): bool {
        return $key !== ''
            && !str_starts_with($key, LockStoreInterface::KEY_PREFIX);
    }
}
