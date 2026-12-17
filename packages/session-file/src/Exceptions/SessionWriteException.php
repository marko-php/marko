<?php

declare(strict_types=1);

namespace Marko\Session\File\Exceptions;

use Marko\Core\Exceptions\MarkoException;
use Throwable;

class SessionWriteException extends MarkoException
{
    public static function partialWrite(
        string $path,
        int $written,
        int $expected,
    ): self {
        return new self(
            message: "Session write failed: wrote $written of $expected bytes",
            context: "Session file: $path",
            suggestion: 'Check available disk space and file system permissions',
        );
    }

    public static function truncateFailed(
        string $path,
    ): self {
        return new self(
            message: 'Session file truncation failed',
            context: "Session file: $path",
            suggestion: 'Check available disk space and file system permissions',
        );
    }

    public static function notOpenable(
        string $path,
    ): self {
        return new self(
            message: 'Session file exists but could not be opened for writing',
            context: "Session file: $path",
            suggestion: 'Check the file permissions and ownership, and that the session path is a directory of regular session files',
        );
    }

    public static function directoryNotCreatable(
        string $path,
        string $reason,
        ?Throwable $previous = null,
    ): self {
        return new self(
            message: "Session directory could not be created: $reason",
            context: "Session directory: $path",
            suggestion: 'Check that the parent directory exists and is writable, or change session.path',
            previous: $previous,
        );
    }
}
