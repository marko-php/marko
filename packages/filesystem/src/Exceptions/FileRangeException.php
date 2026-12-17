<?php

declare(strict_types=1);

namespace Marko\Filesystem\Exceptions;

/**
 * Thrown for a byte range that cannot be read. Named so it is not mistaken for
 * the SPL RangeException.
 */
class FileRangeException extends FilesystemException
{
    public static function invalid(
        string $path,
        int $offset,
        ?int $length,
    ): self {
        $lengthText = $length === null ? 'to the end' : "length $length";

        return new self(
            message: "Invalid byte range for '$path': offset $offset, $lengthText",
            context: "Requested path: $path",
            suggestion: 'Use an offset of 0 or more and a length of 1 or more, or no length to read to the end',
        );
    }

    public static function outsideFile(
        string $path,
        int $offset,
        ?int $size,
    ): self {
        $sizeText = $size === null ? 'the end of the file' : "the file size of $size bytes";

        return new self(
            message: "Byte range for '$path' starts at offset $offset, which is at or past $sizeText",
            context: "Requested path: $path",
            suggestion: 'Start the range before the end of the file',
        );
    }

    public static function shortRead(
        string $path,
        int $expected,
        int $read,
        ?string $reason = null,
    ): self {
        $reasonText = $reason === null ? '' : ", reason: $reason";

        return new self(
            message: "Read only $read of $expected expected bytes from '$path'",
            context: "Requested path: $path$reasonText",
            suggestion: 'The file may have changed or the storage ended the read early; try the read again',
        );
    }
}
