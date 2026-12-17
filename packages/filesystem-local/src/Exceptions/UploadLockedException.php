<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\Exceptions;

use Marko\Filesystem\Exceptions\UploadException;

/**
 * Its own type so the HTTP layer can answer a part or completion that collides
 * with another one (409) apart from an unknown upload (404), never by message.
 */
class UploadLockedException extends UploadException
{
    public static function forPart(
        string $id,
        int $partNumber,
    ): self {
        return new self(
            message: "Part $partNumber of upload '$id' cannot be written now: it is being written by another request or the upload is being completed",
            context: "Upload id: $id, part: $partNumber",
            suggestion: 'Wait for the other request to finish and send the part again',
        );
    }

    public static function forUpload(
        string $id,
    ): self {
        return new self(
            message: "Upload '$id' is busy: a part is being written or the upload is already being completed",
            context: "Upload id: $id",
            suggestion: 'Wait for the running requests to finish and try again',
        );
    }
}
