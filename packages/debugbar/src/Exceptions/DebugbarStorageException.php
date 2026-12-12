<?php

declare(strict_types=1);

namespace Marko\Debugbar\Exceptions;

use Marko\Core\Exceptions\MarkoException;
use Throwable;

class DebugbarStorageException extends MarkoException
{
    public static function directoryNotCreatable(
        string $directory,
        ?string $reason = null,
        ?Throwable $previous = null,
    ): self {
        return new self(
            message: "Unable to create debugbar storage directory '$directory'".self::withReason($reason),
            context: 'While storing a debugbar profile',
            suggestion: 'Make the parent directory writable by the PHP process, or change debugbar.storage.path',
            previous: $previous,
        );
    }

    public static function fileNotWritable(
        string $file,
        ?string $reason = null,
        ?Throwable $previous = null,
    ): self {
        return new self(
            message: "Unable to write debugbar profile '$file'".self::withReason($reason),
            context: 'While storing a debugbar profile',
            suggestion: 'Make the debugbar storage directory writable by the PHP process, or change debugbar.storage.path',
            previous: $previous,
        );
    }

    private static function withReason(
        ?string $reason,
    ): string {
        return $reason === null ? '' : ': '.$reason;
    }
}
