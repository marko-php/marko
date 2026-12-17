<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\Upload;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Filesystem\Config\FilesystemConfig;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\UploadException;
use Marko\Filesystem\Exceptions\UploadNotFoundException;
use Marko\Filesystem\Local\Exceptions\UploadLockedException;
use Marko\Filesystem\Local\Factory\LocalFilesystemFactory;
use Marko\Filesystem\Local\SignedUrl\LocalSignedUrls;
use Marko\Filesystem\Values\UploadSession;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\Exceptions\InvalidSignatureException;
use Marko\Routing\Exceptions\MalformedJsonException;
use Marko\Routing\Exceptions\RequestBodyStreamException;
use Marko\Routing\Exceptions\RequestBodyTooLargeException;
use Marko\Routing\Exceptions\UrlSigningException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Middleware\MiddlewareInterface;
use ReflectionException;

/**
 * Receives one part of a direct upload and answers the request itself: it never calls $next.
 *
 * A signed URL is its own proof, and this route is not a form of the app. CsrfMiddleware runs
 * innermost, after the route's own middleware, and would ask a browser that uploads straight to
 * storage for a token it does not have. A package cannot exclude CsrfMiddleware either: excluding
 * middleware that is not installed fails boot.
 */
readonly class ReceivePartMiddleware implements MiddlewareInterface
{
    public function __construct(
        private LocalSignedUrls $localSignedUrls,
        private FilesystemConfig $filesystemConfig,
        private LocalFilesystemFactory $localFilesystemFactory,
    ) {}

    /**
     * @throws HttpException|InvalidSignatureException|FilesystemException|UploadException|UrlSigningException|ConfigNotFoundException|MalformedJsonException|RequestBodyTooLargeException|RequestBodyStreamException|ArgumentException|BindingException|CircularDependencyException|PluginException|PreferenceConflictException|ReflectionException
     */
    public function handle(
        Request $request,
        callable $next,
    ): Response {
        $this->assertBodyIsNotParsed($request);

        ['disk' => $disk, 'upload' => $uploadId, 'part' => $partNumber] = $this->localSignedUrls->verify(
            $request,
            'disk',
            'upload',
            'part',
        );
        $store = $this->localFilesystemFactory->createUploadStore($disk, $this->filesystemConfig->getDisk($disk));

        try {
            $session = $store->session($uploadId);
        } catch (UploadNotFoundException) {
            throw HttpException::notFound();
        }

        $partNumber = $this->partNumber($partNumber, $session);
        $this->assertLengthDeclared($request, $session->partLength($partNumber));

        try {
            $store->writePart($session, $partNumber, $request->bodyStream());
        } catch (UploadNotFoundException) {
            throw HttpException::notFound();
        } catch (UploadLockedException) {
            throw HttpException::conflict('This part is being written by another request, try again');
        } catch (UploadException) {
            throw HttpException::badRequest('The part is shorter than its Content-Length');
        }

        return new Response(statusCode: 204);
    }

    /**
     * The signer reads a JSON or a urlencoded body into memory once the signature is right, and PHP
     * parses a multipart body into $_POST and $_FILES first. A part is neither: refuse them before
     * anything reads the body.
     *
     * @throws HttpException
     */
    private function assertBodyIsNotParsed(
        Request $request,
    ): void {
        $mediaType = strtolower(trim(explode(';', $request->header('Content-Type', ''))[0]));

        if (
            $request->isJson()
            || $mediaType === 'application/x-www-form-urlencoded'
            || $mediaType === 'multipart/form-data'
        ) {
            throw new HttpException(
                statusCode: 415,
                message: 'Send the part as a raw body, for example with Content-Type application/octet-stream',
            );
        }
    }

    /**
     * @throws HttpException
     */
    private function assertLengthDeclared(
        Request $request,
        int $partLength,
    ): void {
        $declared = $request->header('Content-Length');

        if (
            $declared === null
            || $declared === ''
        ) {
            throw new HttpException(statusCode: 411, message: 'Send the part with a Content-Length header');
        }

        if ($declared !== (string) $partLength) {
            throw HttpException::badRequest("This part is exactly $partLength bytes long");
        }
    }

    /**
     * Only digits, and a part this upload has.
     *
     * @throws HttpException
     */
    private function partNumber(
        string $value,
        UploadSession $session,
    ): int {
        $partNumber = (int) $value;

        if (
            preg_match('/^[0-9]+$/D', $value) !== 1
            || $partNumber < 1
            || $partNumber > $session->partCount()
        ) {
            throw HttpException::notFound();
        }

        return $partNumber;
    }
}
