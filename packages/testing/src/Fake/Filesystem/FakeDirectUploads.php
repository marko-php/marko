<?php

declare(strict_types=1);

namespace Marko\Testing\Fake\Filesystem;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Filesystem\Contracts\DirectUploadInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\PathException;
use Marko\Filesystem\Exceptions\UploadException;
use Marko\Filesystem\Exceptions\UploadNotFoundException;
use Marko\Filesystem\Path\BackslashPolicy;
use Marko\Filesystem\Path\PathNormalizer;
use Marko\Filesystem\Values\FileInfo;
use Marko\Filesystem\Values\UploadSession;
use Marko\Testing\Exceptions\AssertionFailedException;
use Time\Duration;

/**
 * The direct uploads of a FakeFilesystem. The code under test begins an upload and hands out part
 * URLs; the test plays the browser and sends the bytes of a part with receivePart().
 */
class FakeDirectUploads implements DirectUploadInterface
{
    private int $uploadCount = 0;

    /**
     * The sessions that began an upload, by upload id.
     *
     * @var array<string, UploadSession>
     */
    private array $sessions = [];

    /**
     * Part URLs by URL.
     *
     * @var array<string, array{id: string, part: int}>
     */
    private array $urls = [];

    /**
     * Received parts by upload id, then part number.
     *
     * @var array<string, array<int, string>>
     */
    private array $parts = [];

    public function __construct(
        private readonly FilesystemInterface $filesystem,
        private readonly FakeSignedUrls $signedUrls,
    ) {}

    /**
     * @throws FilesystemException|PathException|UploadException
     */
    public function beginUpload(
        string $path,
        int $size,
        int $partSize,
    ): UploadSession {
        $normalized = new PathNormalizer(BackslashPolicy::Reject)->normalize($path);

        if ($normalized === '') {
            throw PathException::invalidPath(
                path: $path,
                reason: 'An upload needs the path of a file, not the disk root',
            );
        }

        if (str_ends_with($path, '/')) {
            throw PathException::invalidPath(
                path: $path,
                reason: 'An upload needs the path of a file, not a directory: remove the trailing slash',
            );
        }

        $id = 'upload-' . ++$this->uploadCount;

        return $this->sessions[$id] = new UploadSession($normalized, $id, $size, $partSize);
    }

    /**
     * @throws FilesystemException|InvalidDurationException|UploadException|UploadNotFoundException
     */
    public function partUrl(
        UploadSession $session,
        int $partNumber,
        Duration $expiration,
    ): string {
        $this->assertMatches($session);
        $session->partLength($partNumber);
        $url = $this->signedUrls->partUrl($session->id, $partNumber, $expiration);
        $this->urls[$url] = ['id' => $session->id, 'part' => $partNumber];

        return $url;
    }

    /**
     * @throws AssertionFailedException|UploadNotFoundException
     */
    public function receivePart(
        string $url,
        string $contents,
    ): void {
        $part = $this->urls[$url] ?? throw AssertionFailedException::unknownUploadUrl($url);

        if ($this->signedUrls->hasExpired($url)) {
            throw AssertionFailedException::expiredUploadUrl($url);
        }

        if (!isset($this->sessions[$part['id']])) {
            throw UploadNotFoundException::forId($part['id']);
        }

        $this->parts[$part['id']][$part['part']] = $contents;
    }

    /**
     * @throws FilesystemException|UploadException|UploadNotFoundException
     */
    public function completeUpload(
        UploadSession $session,
    ): FileInfo {
        $this->assertMatches($session);
        $parts = $this->parts[$session->id] ?? [];
        $missing = array_values(array_filter(
            range(1, $session->partCount()),
            fn (int $partNumber): bool => !isset($parts[$partNumber]),
        ));

        if ($missing !== []) {
            throw UploadException::partsMissing(session: $session, missingParts: $missing);
        }

        ksort($parts);

        foreach ($parts as $partNumber => $contents) {
            if (strlen($contents) !== $session->partLength($partNumber)) {
                throw UploadException::partSizeMismatch(
                    session: $session,
                    partNumber: $partNumber,
                    expected: $session->partLength($partNumber),
                    actual: strlen($contents),
                );
            }
        }

        $this->filesystem->write($session->path, implode('', $parts));
        $this->end($session);

        return $this->filesystem->info($session->path);
    }

    public function abortUpload(
        UploadSession $session,
    ): void {
        $this->end($session);
    }

    /**
     * @throws AssertionFailedException
     */
    public function assertNoPending(): void
    {
        if ($this->sessions !== []) {
            throw AssertionFailedException::pendingUploads(
                array_values(array_map(
                    fn (UploadSession $session): string => $session->path,
                    $this->sessions,
                )),
            );
        }
    }

    /**
     * Drop every pending upload. The count of begun uploads goes on, so an old session never matches a new upload.
     */
    public function clear(): void
    {
        $this->sessions = [];
        $this->parts = [];
    }

    private function end(
        UploadSession $session,
    ): void {
        unset($this->sessions[$session->id], $this->parts[$session->id]);
    }

    /**
     * @throws UploadException|UploadNotFoundException
     */
    private function assertMatches(
        UploadSession $session,
    ): void {
        $began = $this->sessions[$session->id] ?? throw UploadNotFoundException::forId($session->id);

        if (
            $session->path !== $began->path
            || $session->size !== $began->size
            || $session->partSize !== $began->partSize
        ) {
            throw new UploadException(
                message: "The session of upload $session->id does not match the upload that began it",
                context: "Session: path '$session->path', size $session->size, part size $session->partSize; began with: path '$began->path', size $began->size, part size $began->partSize",
                suggestion: 'Pass the session beginUpload() returned, unchanged',
            );
        }
    }
}
