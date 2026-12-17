<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\Upload;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Filesystem\Contracts\DirectUploadInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\PathException;
use Marko\Filesystem\Exceptions\UploadException;
use Marko\Filesystem\Exceptions\UploadNotFoundException;
use Marko\Filesystem\Exceptions\UploadStoredException;
use Marko\Filesystem\Local\SignedUrl\LocalSignedUrls;
use Marko\Filesystem\Values\FileInfo;
use Marko\Filesystem\Values\UploadSession;
use Marko\Routing\Exceptions\UrlGenerationException;
use Marko\Routing\Exceptions\UrlSigningException;
use Random\RandomException;
use Time\Duration;

/**
 * Lets a browser upload a file to a local disk in parts: each part is sent with PUT to a signed URL.
 *
 * It uses routing only through type hints, so it loads without marko/routing.
 */
readonly class LocalDirectUpload implements DirectUploadInterface
{
    public function __construct(
        private string $diskName,
        private FilesystemInterface $disk,
        private LocalUploadStore $localUploadStore,
        private LocalSignedUrls $localSignedUrls,
        private UploadsLocation $uploadsLocation,
    ) {}

    /**
     * @throws FilesystemException|PathException|RandomException|UploadException
     */
    public function beginUpload(
        string $path,
        int $size,
        int $partSize,
    ): UploadSession {
        $filePath = $this->uploadsLocation->filePath($this->diskName, $path, 'An upload');

        // The normalized path has no trailing slash, so the file would be named like the directory.
        if (str_ends_with($path, '/')) {
            throw PathException::invalidPath(
                $path,
                'An upload needs the path of a file, not a directory: remove the trailing slash',
            );
        }

        return $this->localUploadStore->create($filePath, $size, $partSize);
    }

    /**
     * @throws FilesystemException|UploadException|UploadNotFoundException|UrlGenerationException|UrlSigningException|ConfigNotFoundException|InvalidDurationException
     */
    public function partUrl(
        UploadSession $session,
        int $partNumber,
        Duration $expiration,
    ): string {
        $this->localUploadStore->assertMatches($session);
        $session->partLength($partNumber);

        $url = $this->localSignedUrls->partUrl($this->diskName, $session->id, $partNumber, $expiration);
        $this->localUploadStore->touch($session->id);

        return $url;
    }

    /**
     * @throws FilesystemException|UploadException|UploadNotFoundException|UploadStoredException
     */
    public function completeUpload(
        UploadSession $session,
    ): FileInfo {
        $this->localUploadStore->assertMatches($session);
        $this->localUploadStore->complete(
            $session,
            function (mixed $handle) use ($session): void {
                if (!$this->disk->writeStream($session->path, $handle)) {
                    throw new FilesystemException(
                        message: "The disk '$this->diskName' did not store the file '$session->path'",
                        context: "Completing upload $session->id: writeStream() returned false",
                        suggestion: 'Check the plugins and Preferences of the disk, then complete the upload again or abort it',
                    );
                }
            },
        );

        try {
            return $this->disk->info($session->path);
        } catch (FilesystemException $e) {
            throw UploadStoredException::infoUnavailable($session, $e);
        }
    }

    /**
     * @throws FilesystemException|UploadException
     */
    public function abortUpload(
        UploadSession $session,
    ): void {
        $this->localUploadStore->remove($session->id);
    }
}
