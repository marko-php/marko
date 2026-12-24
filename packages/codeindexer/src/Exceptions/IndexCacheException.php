<?php

declare(strict_types=1);

namespace Marko\CodeIndexer\Exceptions;

use Marko\Core\Exceptions\MarkoException;
use Throwable;

class IndexCacheException extends MarkoException
{
    public static function cacheDirUnwritable(
        string $path,
        ?string $reason = null,
        ?Throwable $previous = null,
    ): self {
        return new self(
            message: "Cannot write to index cache: $path",
            context: self::withReason(context: 'While building or saving the codeindexer cache', reason: $reason),
            suggestion: 'Ensure the .marko directory is writable, or remove a stale cache file',
            previous: $previous,
        );
    }

    public static function cacheNotRemovable(
        string $path,
        ?string $reason = null,
        ?Throwable $previous = null,
    ): self {
        return new self(
            message: "Cannot remove index cache: $path",
            context: self::withReason(context: 'While invalidating the codeindexer cache', reason: $reason),
            suggestion: 'Ensure the .marko directory is writable by the current user, or delete the cache file manually',
            previous: $previous,
        );
    }

    private static function withReason(
        string $context,
        ?string $reason,
    ): string {
        return ($reason === null || $reason === '')
            ? $context
            : "$context: $reason";
    }
}
