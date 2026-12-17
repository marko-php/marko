<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\Exceptions;

use Marko\Filesystem\Exceptions\UploadException;

class UploadStateException extends UploadException
{
    public static function sessionDiffers(
        string $id,
        string $field,
    ): self {
        return new self(
            message: "The upload session does not match the upload '$id': the $field differs",
            context: "Upload id: $id, field: $field",
            suggestion: 'Use the session that beginUpload() returned for this upload, and never one built from client input',
        );
    }
}
