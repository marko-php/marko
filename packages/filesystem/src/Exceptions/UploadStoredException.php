<?php

declare(strict_types=1);

namespace Marko\Filesystem\Exceptions;

use Marko\Filesystem\Values\UploadSession;
use Throwable;

/**
 * The upload finished and the file is stored, but its information could not be
 * read afterwards. Not an UploadException: nothing is wrong with the upload, and
 * completing it again would report an unknown upload.
 */
class UploadStoredException extends FilesystemException
{
    public static function infoUnavailable(
        UploadSession $session,
        Throwable $previous,
    ): self {
        return new self(
            message: "The upload of '$session->path' is complete and the file is stored, but its information could not be read",
            context: "Upload id: $session->id, reason: {$previous->getMessage()}",
            suggestion: 'Do not complete the upload again; read the file with info(), and check the permission to read it (S3: s3:GetObject)',
            previous: $previous,
        );
    }
}
