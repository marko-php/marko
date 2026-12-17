<?php

declare(strict_types=1);

namespace Marko\Testing\Fake\Filesystem;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\PathException;
use Time\Duration;

/**
 * The temporary URLs of a FakeFilesystem. Like the real drivers it does not check that the file exists.
 */
readonly class FakeTemporaryUrls implements TemporaryUrlInterface
{
    public function __construct(
        private FakeSignedUrls $signedUrls,
    ) {}

    /**
     * @throws FilesystemException|PathException|InvalidDurationException
     */
    public function temporaryUrl(
        string $path,
        Duration $expiration,
    ): string {
        return $this->signedUrls->fileUrl($path, $expiration);
    }
}
