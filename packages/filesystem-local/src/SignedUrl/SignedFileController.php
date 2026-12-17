<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\SignedUrl;

use JsonException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\PathException;
use Marko\Filesystem\Local\Upload\UploadsLocation;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Exceptions\FileResponseException;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\Exceptions\InvalidSignatureException;
use Marko\Routing\Exceptions\MalformedJsonException;
use Marko\Routing\Exceptions\RangeNotSatisfiableException;
use Marko\Routing\Exceptions\RequestBodyStreamException;
use Marko\Routing\Exceptions\RequestBodyTooLargeException;
use Marko\Routing\Exceptions\UrlSigningException;
use Marko\Routing\File\FilesystemFileSource;
use Marko\Routing\Http\FileResponse;
use Marko\Routing\Http\FileResponseFactory;
use Marko\Routing\Http\Request;

/**
 * Serves a file of a local disk to whoever holds its signed URL.
 *
 * It uses routing only through attributes and type hints, so it loads without marko/routing.
 */
readonly class SignedFileController
{
    public function __construct(
        private LocalSignedUrls $localSignedUrls,
        private FilesystemManagerInterface $filesystemManager,
        private FileResponseFactory $fileResponseFactory,
        private UploadsLocation $uploadsLocation,
    ) {}

    /**
     * @throws HttpException|InvalidSignatureException|FilesystemException|JsonException|UrlSigningException|ConfigNotFoundException|MalformedJsonException|RequestBodyTooLargeException|RequestBodyStreamException|FileResponseException|RangeNotSatisfiableException
     */
    #[Get('/_storage/file', name: 'filesystem.local.file')]
    public function show(
        Request $request,
    ): FileResponse {
        ['disk' => $diskName, 'path' => $path] = $this->localSignedUrls->verify($request, 'disk', 'path');
        $disk = $this->filesystemManager->disk($diskName);

        try {
            // A URL signed before uploads_path was configured must not hand out upload state.
            $isFile = !$this->uploadsLocation->contains($diskName, $path)
                && $disk->isFile($path);
        } catch (PathException) {
            $isFile = false;
        }

        if (!$isFile) {
            throw HttpException::notFound();
        }

        // A shared cache (CDN, proxy) must not keep the file and serve it after the URL expired.
        return $this->fileResponseFactory->fromSource($request, new FilesystemFileSource($disk, $path))
            ->withHeader('Cache-Control', 'private');
    }
}
