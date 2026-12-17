<?php

declare(strict_types=1);

namespace Marko\Filesystem\Contracts;

use Marko\Filesystem\Exceptions\FilesystemException;
use Time\Duration;

/**
 * A disk that can hand out a time-limited URL to download a file.
 *
 * For downloads only. To let a browser send a file to the disk, use
 * DirectUploadInterface.
 */
interface TemporaryUrlInterface
{
    /**
     * Build a signed URL that serves the file until the expiration has passed.
     *
     * The URL is a credential: do not log it or put it in an exception message.
     *
     * @throws FilesystemException When the path is invalid or the expiration is not positive
     */
    public function temporaryUrl(
        string $path,
        Duration $expiration,
    ): string;
}
