<?php

declare(strict_types=1);

namespace Marko\Filesystem\Exceptions;

/**
 * Its own type so the HTTP layer and apps can tell an unknown upload from the
 * other upload failures.
 */
class UploadNotFoundException extends UploadException
{
    public static function forId(
        string $id,
    ): self {
        return new self(
            message: "Upload not found: '$id'",
            context: "Upload id: $id",
            suggestion: 'The upload may have been completed, aborted or removed for being idle; begin a new upload',
        );
    }
}
