<?php

declare(strict_types=1);

namespace Marko\Filesystem\Exceptions;

use Marko\Filesystem\Values\UploadSession;

class UploadException extends FilesystemException
{
    /**
     * @param list<int> $missingParts
     */
    public static function partsMissing(
        UploadSession $session,
        array $missingParts,
    ): self {
        $parts = implode(', ', $missingParts);

        return new self(
            message: "Cannot complete the upload of '$session->path': parts missing: $parts",
            context: "Upload id: $session->id, expected parts: {$session->partCount()}",
            suggestion: 'Send the missing parts and complete the upload again, or abort the upload',
        );
    }

    public static function partSizeMismatch(
        UploadSession $session,
        int $partNumber,
        int $expected,
        int $actual,
    ): self {
        return new self(
            message: "Cannot complete the upload of '$session->path': part $partNumber has $actual bytes, expected $expected",
            context: "Upload id: $session->id, part: $partNumber, expected bytes: $expected, received bytes: $actual",
            suggestion: "Send part $partNumber again with exactly $expected bytes and complete the upload again, or abort the upload",
        );
    }

    public static function invalidPartNumber(
        int $partNumber,
        int $partCount,
    ): self {
        return new self(
            message: "Invalid part number $partNumber: this upload has parts 1 to $partCount",
            context: "Part number: $partNumber, part count: $partCount",
            suggestion: "Use a part number from 1 to $partCount",
        );
    }

    /**
     * @param string $field What was too small, for example 'size' or 'part size'
     */
    public static function invalidSize(
        string $field,
        int $value,
    ): self {
        return new self(
            message: "Upload $field must be at least 1 byte, got $value",
            context: "Upload $field: $value",
            suggestion: 'Write an empty file with write() and give a direct upload a size and part size of at least 1 byte',
        );
    }
}
