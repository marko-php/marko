<?php

declare(strict_types=1);

namespace Marko\Routing\Exceptions;

use Marko\Core\Exceptions\MarkoException;
use Throwable;

/**
 * The raw request body could not be copied or streamed: the source or the target is unusable, or a
 * read or write failed. A server-side fault, not a client error, so it is not an HTTP exception.
 */
class RequestBodyStreamException extends MarkoException
{
    public static function targetNotWritable(
        string $reason,
    ): self {
        return new self(
            message: 'The request body cannot be copied to this target.',
            context: "The target is not an open stream that can be written to: $reason.",
            suggestion: 'Pass a stream opened for writing, for example fopen($path, \'wb\').',
        );
    }

    public static function notAStream(
        mixed $value,
    ): self {
        $type = get_debug_type($value);

        return new self(
            message: 'The request body needs an open, readable stream.',
            context: "Got $type, which is not an open stream resource that can be read.",
            suggestion: 'Pass a stream opened for reading, for example fopen($path, \'rb\').',
        );
    }

    public static function unreadable(
        ?string $reason,
        ?Throwable $previous = null,
    ): self {
        $detail = $reason === null ? 'the read failed' : $reason;

        return new self(
            message: 'The request body could not be read.',
            context: "Reading the body stream failed: $detail.",
            suggestion: 'Check that the connection was not closed or cut off, and that the stream is readable.',
            previous: $previous,
        );
    }

    public static function alreadyConsumed(): self
    {
        return new self(
            message: 'The request body can no longer be read.',
            context: 'The stream that holds the body was closed, cannot be rewound, or was read before and cannot seek.',
            suggestion: 'Read the body once (body(), copyBodyTo() or bodyStream()) and do not close the stream bodyStream() returns.',
        );
    }

    public static function writeFailed(
        int $writtenLength,
        ?string $reason,
        ?Throwable $previous = null,
    ): self {
        $detail = $reason === null ? 'the target accepted no more bytes' : $reason;

        return new self(
            message: 'The request body could not be written to the target.',
            context: "Writing stopped after $writtenLength bytes: $detail. The target holds an incomplete copy.",
            suggestion: 'Check the free space and the state of the target, and delete the incomplete copy.',
            previous: $previous,
        );
    }
}
