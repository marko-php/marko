<?php

declare(strict_types=1);

namespace Marko\Filesystem\Exceptions;

use Throwable;

class PermissionException extends FilesystemException
{
    public static function cannotRead(
        string $path,
        ?string $reason = null,
        ?Throwable $previous = null,
    ): self {
        return new self(
            message: "Cannot read file: '$path'",
            context: self::withReason('File is not readable', $reason),
            suggestion: 'Check file permissions and ensure the web server has read access',
            previous: $previous,
        );
    }

    public static function cannotWrite(
        string $path,
        ?string $reason = null,
        ?Throwable $previous = null,
    ): self {
        return new self(
            message: "Cannot write to: '$path'",
            context: self::withReason('Directory or file is not writable', $reason),
            suggestion: 'Check directory permissions and ensure the web server has write access',
            previous: $previous,
        );
    }

    public static function cannotDelete(
        string $path,
        ?string $reason = null,
        ?Throwable $previous = null,
    ): self {
        return new self(
            message: "Cannot delete: '$path'",
            context: self::withReason('Insufficient permissions to delete', $reason),
            suggestion: 'Check file/directory permissions',
            previous: $previous,
        );
    }

    private static function withReason(
        string $context,
        ?string $reason,
    ): string {
        return $reason === null ? $context : "$context: $reason";
    }
}
