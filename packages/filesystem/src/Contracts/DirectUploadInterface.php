<?php

declare(strict_types=1);

namespace Marko\Filesystem\Contracts;

use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\UploadException;
use Marko\Filesystem\Exceptions\UploadNotFoundException;
use Marko\Filesystem\Exceptions\UploadStoredException;
use Marko\Filesystem\Values\FileInfo;
use Marko\Filesystem\Values\UploadSession;
use Time\Duration;

/**
 * A disk that lets a browser send a large file in parts straight to storage.
 *
 * The UploadSession is server-side data. The app stores it (session, database)
 * and never takes it from the client; the client only gets part URLs.
 * An empty file is written with write(), not uploaded.
 */
interface DirectUploadInterface
{
    /**
     * Start an upload of exactly $size bytes in parts of $partSize bytes (the last part is the rest).
     *
     * @throws UploadException|FilesystemException
     */
    public function beginUpload(
        string $path,
        int $size,
        int $partSize,
    ): UploadSession;

    /**
     * Build a signed URL the client sends part $partNumber (from 1) to with PUT.
     *
     * The URL is a credential: do not log it or put it in an exception message.
     *
     * @throws UploadException|UploadNotFoundException|FilesystemException
     */
    public function partUrl(
        UploadSession $session,
        int $partNumber,
        Duration $expiration,
    ): string;

    /**
     * Join the parts into the file. The driver asks the storage which parts arrived.
     *
     * A refused completion (missing or wrong part) leaves the upload open, so the
     * part can be sent again or the upload aborted.
     *
     * UploadStoredException means the upload succeeded and the file is stored, but
     * its information could not be read: do not complete the upload again.
     *
     * @throws UploadException|UploadNotFoundException|UploadStoredException|FilesystemException
     */
    public function completeUpload(
        UploadSession $session,
    ): FileInfo;

    /**
     * Drop the upload and the parts received so far.
     *
     * @throws FilesystemException When the storage fails
     */
    public function abortUpload(
        UploadSession $session,
    ): void;
}
