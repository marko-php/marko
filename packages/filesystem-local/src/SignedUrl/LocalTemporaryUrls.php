<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\SignedUrl;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Routing\Exceptions\UrlGenerationException;
use Marko\Routing\Exceptions\UrlSigningException;
use Time\Duration;

readonly class LocalTemporaryUrls implements TemporaryUrlInterface
{
    public function __construct(
        private string $diskName,
        private LocalSignedUrls $localSignedUrls,
    ) {}

    /**
     * @throws FilesystemException|UrlGenerationException|UrlSigningException|ConfigNotFoundException|InvalidDurationException
     */
    public function temporaryUrl(
        string $path,
        Duration $expiration,
    ): string {
        return $this->localSignedUrls->fileUrl($this->diskName, $path, $expiration);
    }
}
