<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\Filesystem;

use Closure;
use Marko\Core\Support\ErrorCapture;
use Marko\Core\Support\StreamContext;
use Marko\Filesystem\Contracts\DirectoryListingInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Contracts\RangedReadInterface;
use Marko\Filesystem\Exceptions\FileNotFoundException;
use Marko\Filesystem\Exceptions\FileRangeException;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\PathException;
use Marko\Filesystem\Exceptions\PermissionException;
use Marko\Filesystem\Path\BackslashPolicy;
use Marko\Filesystem\Path\PathNormalizer;
use Marko\Filesystem\Stream\RangeReader;
use Marko\Filesystem\Values\DirectoryEntry;
use Marko\Filesystem\Values\DirectoryListing;
use Marko\Filesystem\Values\FileInfo;
use StreamException;
use Throwable;

readonly class LocalFilesystem implements FilesystemInterface, RangedReadInterface
{
    private PathNormalizer $pathNormalizer;

    public function __construct(
        private string $basePath,
        private bool $isPublic = false,
    ) {
        $this->pathNormalizer = new PathNormalizer(BackslashPolicy::Translate);
    }

    /**
     * @throws PathException
     */
    public function exists(
        string $path,
    ): bool {
        return file_exists($this->fullPath($path));
    }

    /**
     * @throws PathException
     */
    public function isFile(
        string $path,
    ): bool {
        return is_file($this->fullPath($path));
    }

    /**
     * @throws PathException
     */
    public function isDirectory(
        string $path,
    ): bool {
        return is_dir($this->fullPath($path));
    }

    /**
     * @throws FileNotFoundException|PathException
     */
    public function info(
        string $path,
    ): FileInfo {
        $fullPath = $this->fullPath($path);

        if (!file_exists($fullPath)) {
            throw FileNotFoundException::forPath($path);
        }

        $isDirectory = is_dir($fullPath);
        $size = $isDirectory ? 0 : (filesize($fullPath) ?: 0);
        $lastModified = filemtime($fullPath) ?: 0;
        $mimeType = $isDirectory ? 'directory' : ($this->detectMimeType($fullPath) ?? 'application/octet-stream');

        return new FileInfo(
            $path,
            $size,
            $lastModified,
            $mimeType,
            $isDirectory,
            $this->determineVisibility($fullPath),
        );
    }

    /**
     * @throws PermissionException|FileNotFoundException|FilesystemException
     */
    public function read(
        string $path,
    ): string {
        $fullPath = $this->fullPath($path);

        if (!file_exists($fullPath)) {
            throw FileNotFoundException::forPath($path);
        }

        if (!is_readable($fullPath)) {
            throw PermissionException::cannotRead($path);
        }

        try {
            $contents = file_get_contents($fullPath, context: StreamContext::throwing());
        } catch (StreamException $e) {
            throw $this->readFailed($path, StreamContext::reason($e), $e);
        }

        // Reading a directory returns '' without throwing; the reason is still recorded.
        $reason = StreamContext::lastReason();

        if (
            $contents === false
            || $reason !== null
        ) {
            throw $this->readFailed($path, $reason);
        }

        return $contents;
    }

    /**
     * @throws PathException|PermissionException|FileNotFoundException|FilesystemException
     */
    public function readStream(
        string $path,
    ): mixed {
        $fullPath = $this->fullPath($path);

        if (!file_exists($fullPath)) {
            throw FileNotFoundException::forPath($path);
        }

        if (!is_readable($fullPath)) {
            throw PermissionException::cannotRead($path);
        }

        try {
            $stream = fopen($fullPath, 'rb', context: StreamContext::throwing());
        } catch (StreamException $e) {
            throw $this->openStreamFailed($path, StreamContext::reason($e), $e);
        }

        if ($stream === false) {
            throw $this->openStreamFailed($path, StreamContext::lastReason());
        }

        return $stream;
    }

    /**
     * Opens through readStream(), so a Preference that overrides it keeps working.
     * Not a generator itself: the checks run at the call.
     *
     * @return iterable<string>
     * @throws PathException|PermissionException|FileNotFoundException|FileRangeException|FilesystemException
     */
    public function readRange(
        string $path,
        int $offset,
        ?int $length = null,
    ): iterable {
        if (
            $offset < 0
            || (
                $length !== null
                && $length < 1
            )
        ) {
            throw FileRangeException::invalid(path: $path, offset: $offset, length: $length);
        }

        $stream = $this->readStream($path);

        try {
            $stat = fstat($stream);
            $size = $stat['size'] ?? 0;

            if ((($stat['mode'] ?? 0) & 0170000) === 0040000) {
                throw $this->openStreamFailed($path, 'the path is a directory');
            }

            if ($offset >= $size) {
                throw FileRangeException::outsideFile(path: $path, offset: $offset, size: $size);
            }

            if (ErrorCapture::run($warning, fn (): int => fseek($stream, $offset)) !== 0) {
                throw new FilesystemException(
                    message: "Failed to seek to offset $offset in: '$path'",
                    context: $this->withReason(
                        'fseek did not reach the offset; the stream may not be seekable',
                        $warning,
                    ),
                    suggestion: 'Return a seekable stream from readStream(), or read the whole file instead of a range',
                );
            }
        } catch (Throwable $e) {
            fclose($stream);

            throw $e;
        }

        return RangeReader::read($stream, min($length ?? $size - $offset, $size - $offset), $path);
    }

    /**
     * @throws Throwable|PathException|FilesystemException
     */
    public function write(
        string $path,
        string $contents,
        array $options = [],
    ): bool {
        return $this->writeAtomically(
            $path,
            $options,
            function (string $tempPath) use ($path, $contents): void {
                try {
                    // A short write (full disk) raises a plain warning no stream context stops.
                    $written = ErrorCapture::run(
                        $warning,
                        fn (): int|false => file_put_contents(
                            $tempPath,
                            $contents,
                            LOCK_EX,
                            StreamContext::throwing(),
                        ),
                    );
                } catch (StreamException $e) {
                    throw PermissionException::cannotWrite(
                        path: $path,
                        reason: StreamContext::reason($e),
                        previous: $e,
                    );
                }

                if ($written === false) {
                    throw PermissionException::cannotWrite(
                        path: $path,
                        reason: StreamContext::lastReason() ?? $warning,
                    );
                }
            },
        );
    }

    /**
     * Fill a temp file next to the target, then rename it over the target and set
     * the visibility; the temp file never outlives a failure.
     *
     * @param array{visibility?: string} $options
     * @param Closure(string): void $fillTempFile Writes the whole content to the given path or throws
     * @throws Throwable|PathException|FilesystemException
     */
    private function writeAtomically(
        string $path,
        array $options,
        Closure $fillTempFile,
    ): bool {
        $fullPath = $this->fullPath($path);
        $tempPath = $fullPath . '.tmp.' . uniqid();

        try {
            $this->ensureDirectoryExists(dirname($fullPath));
            $fillTempFile($tempPath);

            try {
                $moved = rename($tempPath, $fullPath, StreamContext::throwing());
            } catch (StreamException $e) {
                throw $this->moveFailed($path, $tempPath, $fullPath, StreamContext::reason($e), $e);
            }

            if (!$moved) {
                throw $this->moveFailed($path, $tempPath, $fullPath, StreamContext::lastReason());
            }

            $visibility = $options['visibility'] ?? ($this->isPublic ? 'public' : 'private');
            $this->setVisibility($path, $visibility);

            return true;
        } catch (Throwable $e) {
            unlink($tempPath, StreamContext::silent());

            throw $e instanceof FilesystemException ? $e : FilesystemException::fromThrowable($e);
        }
    }

    /**
     * @throws Throwable|FilesystemException
     */
    public function writeStream(
        string $path,
        mixed $resource,
        array $options = [],
    ): bool {
        return $this->writeAtomically(
            $path,
            $options,
            $this->copyStreamTo($path, $resource, ?),
        );
    }

    /**
     * stream_copy_to_stream() does not say why it stopped, so a source that has
     * not reached its end afterwards is a failed read. A false result with a
     * warning is a failed write; one without a warning is a source that ran dry
     * (a non-blocking socket), because PHP reports every failed write of a file,
     * except when the source is a socket (observed on PHP 8.6).
     *
     * @param resource $resource
     * @throws PermissionException|FilesystemException
     */
    private function copyStreamTo(
        string $path,
        mixed $resource,
        string $tempPath,
    ): void {
        try {
            $target = fopen($tempPath, 'wb', context: StreamContext::throwing());
        } catch (StreamException $e) {
            throw PermissionException::cannotWrite(path: $path, reason: StreamContext::reason($e), previous: $e);
        }

        if ($target === false) {
            throw PermissionException::cannotWrite(path: $path, reason: StreamContext::lastReason());
        }

        try {
            $copied = ErrorCapture::run(
                $warning,
                fn (): int|false => stream_copy_to_stream($resource, $target),
            );
        } finally {
            fclose($target);
        }

        if ($copied === false) {
            throw $warning === null
                ? $this->streamReadFailed(
                    $path,
                    'The copy stopped without an error, so the source had nothing more to give',
                )
                : PermissionException::cannotWrite(path: $path, reason: $warning);
        }

        // A plain file source is copied without its end-of-file flag being set, so ask for one more byte:
        // the source is complete only when that read gives nothing and the stream is then at its end.
        $extra = feof($resource)
            ? ''
            : ErrorCapture::run($readWarning, fn (): string|false => fread($resource, 1));

        if (
            $extra !== ''
            || !feof($resource)
        ) {
            throw $this->streamReadFailed(
                $path,
                "The source stopped after $copied bytes before its end",
                $readWarning ?? $warning,
            );
        }
    }

    private function streamReadFailed(
        string $path,
        string $context,
        ?string $reason = null,
    ): FilesystemException {
        return new FilesystemException(
            message: "Failed to read the stream for: '$path'",
            context: $this->withReason($context, $reason),
            suggestion: 'Ensure the stream is readable and not closed or interrupted while it is copied',
        );
    }

    /**
     * @throws PathException|PermissionException
     */
    public function append(
        string $path,
        string $contents,
    ): bool {
        $fullPath = $this->fullPath($path);

        $this->ensureDirectoryExists(dirname($fullPath));

        try {
            // A short write (full disk) raises a plain warning no stream context stops.
            $result = ErrorCapture::run(
                $warning,
                fn (): int|false => file_put_contents(
                    $fullPath,
                    $contents,
                    FILE_APPEND | LOCK_EX,
                    StreamContext::throwing(),
                ),
            );
        } catch (StreamException $e) {
            throw PermissionException::cannotWrite(path: $path, reason: StreamContext::reason($e), previous: $e);
        }

        if ($result === false) {
            throw PermissionException::cannotWrite(path: $path, reason: StreamContext::lastReason() ?? $warning);
        }

        return true;
    }

    /**
     * @throws PermissionException|PathException
     */
    public function delete(
        string $path,
    ): bool {
        $fullPath = $this->fullPath($path);

        if (!file_exists($fullPath)) {
            return true;
        }

        if (!is_writable(dirname($fullPath))) {
            throw PermissionException::cannotDelete($path);
        }

        $this->removeFile($fullPath, $path);

        return true;
    }

    /**
     * @throws PermissionException|PathException|FileNotFoundException
     */
    public function copy(
        string $source,
        string $destination,
    ): bool {
        $sourcePath = $this->fullPath($source);
        $destinationPath = $this->fullPath($destination);

        if (!file_exists($sourcePath)) {
            throw FileNotFoundException::forPath($source);
        }

        // copy() raises a plain warning for a directory source or destination that no context stops.
        if (is_dir($sourcePath)) {
            throw PermissionException::cannotRead(path: $source, reason: 'the source is a directory');
        }

        if (is_dir($destinationPath)) {
            throw PermissionException::cannotWrite(path: $destination, reason: 'the destination is a directory');
        }

        $this->ensureDirectoryExists(dirname($destinationPath));

        try {
            $copied = copy($sourcePath, $destinationPath, StreamContext::throwing());
        } catch (StreamException $e) {
            clearstatcache(true, $sourcePath);

            if (!file_exists($sourcePath)) {
                throw FileNotFoundException::forPath($source);
            }

            if (!is_readable($sourcePath)) {
                throw PermissionException::cannotRead(path: $source, reason: StreamContext::reason($e), previous: $e);
            }

            throw PermissionException::cannotWrite(
                path: $destination,
                reason: StreamContext::reason($e),
                previous: $e,
            );
        }

        // A copy that stops halfway (full disk) returns false without throwing.
        if (!$copied) {
            throw PermissionException::cannotWrite(path: $destination, reason: StreamContext::lastReason());
        }

        return true;
    }

    /**
     * @throws PathException|FileNotFoundException|PermissionException
     */
    public function move(
        string $source,
        string $destination,
    ): bool {
        $sourcePath = $this->fullPath($source);
        $destinationPath = $this->fullPath($destination);

        if (!file_exists($sourcePath)) {
            throw FileNotFoundException::forPath($source);
        }

        $this->ensureDirectoryExists(dirname($destinationPath));

        try {
            $moved = rename($sourcePath, $destinationPath, StreamContext::throwing());
        } catch (StreamException $e) {
            clearstatcache(true, $sourcePath);

            if (!file_exists($sourcePath)) {
                throw FileNotFoundException::forPath($source);
            }

            throw PermissionException::cannotWrite(
                path: $destination,
                reason: StreamContext::reason($e),
                previous: $e,
            );
        }

        if (!$moved) {
            throw PermissionException::cannotWrite(path: $destination, reason: StreamContext::lastReason());
        }

        return true;
    }

    /**
     * @throws PathException|FileNotFoundException
     */
    public function size(
        string $path,
    ): int {
        $fullPath = $this->fullPath($path);

        if (!file_exists($fullPath)) {
            throw FileNotFoundException::forPath($path);
        }

        $size = filesize($fullPath);

        return $size !== false ? $size : 0;
    }

    /**
     * @throws FileNotFoundException|PathException
     */
    public function lastModified(
        string $path,
    ): int {
        $fullPath = $this->fullPath($path);

        if (!file_exists($fullPath)) {
            throw FileNotFoundException::forPath($path);
        }

        $time = filemtime($fullPath);

        return $time !== false ? $time : 0;
    }

    /**
     * @throws PathException|FileNotFoundException
     */
    public function mimeType(
        string $path,
    ): string {
        $fullPath = $this->fullPath($path);

        if (!file_exists($fullPath)) {
            throw FileNotFoundException::forPath($path);
        }

        return $this->detectMimeType($fullPath) ?? 'application/octet-stream';
    }

    /**
     * @throws FileNotFoundException|PathException|FilesystemException
     */
    public function listDirectory(
        string $path = '/',
    ): DirectoryListingInterface {
        $fullPath = $this->fullPath($path);

        if (!is_dir($fullPath)) {
            if (!file_exists($fullPath)) {
                throw FileNotFoundException::forPath($path);
            }

            throw new FilesystemException(
                message: "Path is not a directory: '$path'",
                context: 'listDirectory called on a file',
                suggestion: 'Use listDirectory only on directories',
            );
        }

        $entries = [];

        try {
            $items = scandir($fullPath, context: StreamContext::throwing());
        } catch (StreamException $e) {
            throw $this->listFailed($path, StreamContext::reason($e), $e);
        }

        if ($items === false) {
            throw $this->listFailed($path, StreamContext::lastReason());
        }

        foreach ($items as $item) {
            if (
                $item === '.'
                || $item === '..'
            ) {
                continue;
            }

            $itemPath = rtrim($path, '/') . '/' . $item;
            $itemFullPath = $fullPath . '/' . $item;

            $entries[] = new DirectoryEntry(
                ltrim($itemPath, '/'),
                is_dir($itemFullPath),
                is_file($itemFullPath) ? (filesize($itemFullPath) ?: 0) : 0,
                filemtime($itemFullPath) ?: 0,
            );
        }

        return new DirectoryListing($entries);
    }

    /**
     * @throws PathException|PermissionException
     */
    public function makeDirectory(
        string $path,
    ): bool {
        $fullPath = $this->fullPath($path);

        if (is_dir($fullPath)) {
            return true;
        }

        $this->createDirectory($fullPath, $path);

        return true;
    }

    /**
     * @throws PathException|PermissionException
     */
    public function deleteDirectory(
        string $path,
    ): bool {
        $this->pathNormalizer->normalizeForDeletion($path);

        $fullPath = $this->fullPath($path);

        if (is_link($fullPath)) {
            $this->removeFile($fullPath, $path);

            return true;
        }

        if (!is_dir($fullPath)) {
            return true;
        }

        $this->deleteDirectoryRecursively($fullPath);

        return true;
    }

    /**
     * @throws PathException|FileNotFoundException
     */
    public function setVisibility(
        string $path,
        string $visibility,
    ): bool {
        $fullPath = $this->fullPath($path);

        if (!file_exists($fullPath)) {
            throw FileNotFoundException::forPath($path);
        }

        $permissions = $visibility === 'public'
            ? (is_dir($fullPath) ? 0755 : 0644)
            : (is_dir($fullPath) ? 0700 : 0600);

        return chmod($fullPath, $permissions);
    }

    /**
     * @throws FileNotFoundException|PathException
     */
    public function visibility(
        string $path,
    ): string {
        $fullPath = $this->fullPath($path);

        if (!file_exists($fullPath)) {
            throw FileNotFoundException::forPath($path);
        }

        return $this->determineVisibility($fullPath);
    }

    /**
     * @throws PathException
     */
    private function fullPath(
        string $path,
    ): string {
        $normalized = $this->pathNormalizer->normalize($path);
        $fullPath = $normalized === '' ? $this->basePath : $this->basePath . '/' . $normalized;

        $this->assertWithinRoot($fullPath, $path);

        return $fullPath;
    }

    /**
     * Resolve symbolic links and ensure the path stays inside the disk root.
     *
     * The deepest existing ancestor is resolved, so paths that do not exist
     * yet (e.g. write targets) are confined by the directory they would be
     * created in.
     *
     * @throws PathException
     */
    private function assertWithinRoot(
        string $fullPath,
        string $path,
    ): void {
        $root = realpath($this->basePath);

        if ($root === false) {
            return;
        }

        $probe = $fullPath;
        $resolved = realpath($probe);

        while (
            $resolved === false
            && $probe !== $this->basePath
        ) {
            $probe = dirname($probe);
            $resolved = realpath($probe);
        }

        if ($resolved === false) {
            return;
        }

        if (
            $resolved !== $root
            && !str_starts_with($resolved, rtrim($root, '/') . '/')
        ) {
            throw PathException::outsideRoot($path);
        }
    }

    private function readFailed(
        string $path,
        ?string $reason,
        ?Throwable $previous = null,
    ): FilesystemException {
        return new FilesystemException(
            message: "Failed to read file: '$path'",
            context: $this->withReason('file_get_contents returned false', $reason),
            suggestion: 'Check file permissions and ensure the file is readable',
            previous: $previous,
        );
    }

    private function openStreamFailed(
        string $path,
        ?string $reason,
        ?Throwable $previous = null,
    ): FilesystemException {
        return new FilesystemException(
            message: "Failed to open file stream: '$path'",
            context: $this->withReason('fopen returned false', $reason),
            suggestion: 'Check file permissions and ensure the file is readable',
            previous: $previous,
        );
    }

    private function listFailed(
        string $path,
        ?string $reason,
        ?Throwable $previous = null,
    ): FilesystemException {
        return new FilesystemException(
            message: "Failed to list directory: '$path'",
            context: $this->withReason('scandir returned false', $reason),
            suggestion: 'Check directory permissions',
            previous: $previous,
        );
    }

    private function withReason(
        string $context,
        ?string $reason,
    ): string {
        return $reason === null ? $context : "$context: $reason";
    }

    private function moveFailed(
        string $path,
        string $tempPath,
        string $fullPath,
        ?string $reason,
        ?Throwable $previous = null,
    ): FilesystemException {
        return new FilesystemException(
            message: "Failed to move file to final location: '$path'",
            context: $this->withReason("From: $tempPath, To: $fullPath", $reason),
            suggestion: 'Check write permissions for the target directory',
            previous: $previous,
        );
    }

    /**
     * @throws PermissionException
     */
    private function ensureDirectoryExists(
        string $directory,
    ): void {
        if (is_dir($directory)) {
            return;
        }

        $this->createDirectory($directory, $directory);
    }

    /**
     * Another process may create the directory first; that reaches the goal, so it is not a failure.
     *
     * @throws PermissionException
     */
    private function createDirectory(
        string $fullPath,
        string $path,
    ): void {
        try {
            $created = mkdir($fullPath, 0755, true, StreamContext::throwing());
        } catch (StreamException $e) {
            clearstatcache(true, $fullPath);

            if (is_dir($fullPath)) {
                return;
            }

            throw PermissionException::cannotWrite(path: $path, reason: StreamContext::reason($e), previous: $e);
        }

        if (
            !$created
            && !is_dir($fullPath)
        ) {
            throw PermissionException::cannotWrite(path: $path, reason: StreamContext::lastReason());
        }
    }

    /**
     * Another process may remove the path first; that reaches the goal, so it is not a failure.
     *
     * @throws PermissionException
     */
    private function removeFile(
        string $fullPath,
        string $path,
    ): void {
        try {
            $removed = unlink($fullPath, StreamContext::throwing());
        } catch (StreamException $e) {
            if ($this->isGone($fullPath)) {
                return;
            }

            throw PermissionException::cannotDelete(path: $path, reason: StreamContext::reason($e), previous: $e);
        }

        if (
            !$removed
            && !$this->isGone($fullPath)
        ) {
            throw PermissionException::cannotDelete(path: $path, reason: StreamContext::lastReason());
        }
    }

    private function isGone(
        string $fullPath,
    ): bool {
        clearstatcache(true, $fullPath);

        return !file_exists($fullPath)
            && !is_link($fullPath);
    }

    private function detectMimeType(
        string $fullPath,
    ): ?string {
        if (!function_exists('finfo_open')) {
            return null;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);

        if ($finfo === false) {
            return null;
        }

        $mimeType = finfo_file($finfo, $fullPath);

        return $mimeType !== false ? $mimeType : null;
    }

    private function determineVisibility(
        string $fullPath,
    ): string {
        $permissions = fileperms($fullPath);

        if ($permissions === false) {
            return 'private';
        }

        $worldReadable = ($permissions & 0004) !== 0;

        return $worldReadable ? 'public' : 'private';
    }

    /**
     * Entries another process removed first (including whole subdirectories) are skipped.
     *
     * @throws PermissionException
     */
    private function deleteDirectoryRecursively(
        string $directory,
    ): void {
        try {
            $items = scandir($directory, context: StreamContext::throwing());
        } catch (StreamException $e) {
            if ($this->isGone($directory)) {
                return;
            }

            throw PermissionException::cannotDelete(path: $directory, reason: StreamContext::reason($e), previous: $e);
        }

        if ($items === false) {
            if ($this->isGone($directory)) {
                return;
            }

            throw PermissionException::cannotDelete(path: $directory, reason: StreamContext::lastReason());
        }

        foreach ($items as $item) {
            if (
                $item === '.'
                || $item === '..'
            ) {
                continue;
            }

            $path = $directory . '/' . $item;

            if (
                !is_link($path)
                && is_dir($path)
            ) {
                $this->deleteDirectoryRecursively($path);
            } else {
                $this->removeFile($path, $path);
            }
        }

        $this->removeEmptyDirectory($directory);
    }

    /**
     * @throws PermissionException
     */
    private function removeEmptyDirectory(
        string $directory,
    ): void {
        try {
            $removed = rmdir($directory, StreamContext::throwing());
        } catch (StreamException $e) {
            if ($this->isGone($directory)) {
                return;
            }

            throw PermissionException::cannotDelete(path: $directory, reason: StreamContext::reason($e), previous: $e);
        }

        if (
            !$removed
            && !$this->isGone($directory)
        ) {
            throw PermissionException::cannotDelete(path: $directory, reason: StreamContext::lastReason());
        }
    }
}
