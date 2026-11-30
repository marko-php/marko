<?php

declare(strict_types=1);

namespace Marko\Media\Service;

use Marko\Core\Upload\UploadedPathRegistry;
use Marko\Media\Contracts\UploadedFileCheckerInterface;

/**
 * Under a web SAPI, only files written by PHP's upload handling (is_uploaded_file())
 * are trusted, so request data cannot point an UploadedFile at an arbitrary local file.
 * Command-line SAPIs have no HTTP upload to verify, so every path is trusted there:
 * the command author is responsible for choosing the source file.
 * The exception is a long-running HTTP runtime (such as the RoadRunner worker) that serves
 * requests under a command-line SAPI: once it has activated the UploadedPathRegistry, only
 * the paths it registered for the current request are trusted.
 */
readonly class UploadedFileChecker implements UploadedFileCheckerInterface
{
    private const array NON_WEB_SAPIS = ['cli', 'phpdbg', 'embed'];

    public function __construct(
        private ?string $sapi = null,
        private UploadedPathRegistry $uploadedPathRegistry = new UploadedPathRegistry(),
    ) {}

    public function isTrusted(
        string $tmpPath,
    ): bool {
        if (in_array($this->sapi ?? PHP_SAPI, self::NON_WEB_SAPIS, true)) {
            return !$this->uploadedPathRegistry->isActive()
                || $this->uploadedPathRegistry->isRegistered($tmpPath);
        }

        return is_uploaded_file($tmpPath);
    }
}
