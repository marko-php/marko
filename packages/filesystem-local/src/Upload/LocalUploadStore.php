<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\Upload;

use Closure;
use JsonException;
use Marko\Core\Support\ErrorCapture;
use Marko\Core\Support\StreamContext;
use Marko\Filesystem\Exceptions\FileRangeException;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\UploadException;
use Marko\Filesystem\Exceptions\UploadNotFoundException;
use Marko\Filesystem\Local\Exceptions\UploadLockedException;
use Marko\Filesystem\Local\Exceptions\UploadStateException;
use Marko\Filesystem\Stream\RangeReader;
use Marko\Filesystem\Values\UploadSession;
use Psr\Clock\ClockInterface;
use Random\RandomException;
use StreamException;
use Throwable;

/**
 * The state of unfinished uploads of one local disk, kept below one directory.
 *
 * Every upload is a directory {id}/ with manifest.json, one sparse data file,
 * a part-{n} marker for every finished part and a lock file. A marker that is
 * not empty means its part is complete. The lock file is never deleted while
 * the upload lives: a second process would lock another inode.
 */
readonly class LocalUploadStore
{
    private const string ID_PATTERN = '/^[0-9a-f]{32}$/D';

    private const string REMOVED_PATTERN = '/^[0-9a-f]{32}\.removed$/D';

    private const int MAX_IDLE_SECONDS = 7 * 86400;

    public function __construct(
        private string $stateDirectory,
        private ClockInterface $clock,
    ) {}

    /**
     * Clears old state first, then writes the manifest last, so a half-made
     * directory is never an upload.
     *
     * @throws FilesystemException|RandomException|UploadException
     */
    public function create(
        string $path,
        int $size,
        int $partSize,
    ): UploadSession {
        $session = new UploadSession(
            $path,
            bin2hex(random_bytes(16)),
            $size,
            $partSize,
        );

        $directory = $this->directory($session->id);
        $this->clearOldState();

        try {
            $made = mkdir($directory, 0700, true, StreamContext::throwing());
        } catch (StreamException $e) {
            throw $this->failure('create the upload directory', $directory, StreamContext::reason($e), $e);
        }

        if (!$made) {
            throw $this->failure('create the upload directory', $directory, 'mkdir returned false');
        }

        $this->createFile($directory . '/lock', '');

        try {
            $manifest = json_encode(
                ['path' => $path, 'size' => $size, 'partSize' => $partSize],
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $e) {
            throw $this->failure('encode the manifest of', $path, $e->getMessage(), $e);
        }

        $this->createFile($directory . '/manifest.json', $manifest);
        $this->stamp($directory . '/manifest.json');

        return $session;
    }

    /**
     * @throws FilesystemException|UploadException
     */
    public function session(
        string $id,
    ): UploadSession {
        $manifestPath = $this->directory($id) . '/manifest.json';

        try {
            $json = file_get_contents($manifestPath, context: StreamContext::throwing());
        } catch (StreamException $e) {
            if (!file_exists($manifestPath)) {
                throw UploadNotFoundException::forId($id);
            }

            throw $this->failure('read the manifest of upload', $id, StreamContext::reason($e), $e);
        }

        try {
            $manifest = json_decode((string) $json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw $this->failure('decode the manifest of upload', $id, $e->getMessage(), $e);
        }

        if (
            !is_array($manifest)
            || !is_string($manifest['path'] ?? null)
            || !is_int($manifest['size'] ?? null)
            || !is_int($manifest['partSize'] ?? null)
        ) {
            throw $this->failure('use the manifest of upload', $id, 'it does not hold a path, size and part size');
        }

        return new UploadSession(
            $manifest['path'],
            $id,
            $manifest['size'],
            $manifest['partSize'],
        );
    }

    /**
     * The session the app kept must equal the manifest.
     *
     * @throws FilesystemException|UploadException
     */
    public function assertMatches(
        UploadSession $session,
    ): void {
        $manifest = $this->session($session->id);

        foreach (['path', 'size', 'partSize'] as $field) {
            if ($manifest->$field !== $session->$field) {
                throw UploadStateException::sessionDiffers(id: $session->id, field: $field);
            }
        }
    }

    /**
     * Refreshes the idle time of an upload.
     *
     * @throws FilesystemException|UploadNotFoundException
     */
    public function touch(
        string $id,
    ): void {
        $manifestPath = $this->directory($id) . '/manifest.json';

        if (!is_file($manifestPath)) {
            throw UploadNotFoundException::forId($id);
        }

        $this->stamp($manifestPath);
    }

    /**
     * Copies one part from a readable stream into the data file, at most as
     * many bytes as the part is long, so a longer source never damages the
     * neighbouring part.
     *
     * @param resource $source
     *
     * @throws FilesystemException|UploadException
     */
    public function writePart(
        UploadSession $session,
        int $partNumber,
        mixed $source,
    ): void {
        $lock = $this->openLock($session->id);

        try {
            if (!$this->tryLock($lock, LOCK_SH, $session->id)) {
                throw UploadLockedException::forPart(id: $session->id, partNumber: $partNumber);
            }

            $this->assertMatches($session);
            $this->copyPart($session, $partNumber, $source);

            try {
                $this->touch($session->id);
            } catch (UploadNotFoundException) {
                // Aborted while the part was written: the part counts for nothing.
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * Hands a read handle on the finished file to $store, then removes the
     * upload. When $store throws, the upload stays. When $store succeeded and
     * only the removal fails, the upload still counts as completed: the file
     * is stored, and the leftover is cleared by a later create().
     *
     * @param Closure(resource): void $store
     *
     * @throws FilesystemException|UploadException
     */
    public function complete(
        UploadSession $session,
        Closure $store,
    ): void {
        $lock = $this->openLock($session->id);

        try {
            if (!$this->tryLock($lock, LOCK_EX, $session->id)) {
                throw UploadLockedException::forUpload($session->id);
            }

            $this->assertMatches($session);
            $this->touch($session->id);
            $this->storeParts($session, $store);

            try {
                $this->discard($session->id);
            } catch (FilesystemException) {
                // The file is stored. What is left of the upload is cleared by
                // a later create(), so a failed removal must not fail the upload.
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * Aborts an upload; one that is gone already is fine. Takes a shared lock,
     * so it does not wait for parts in flight, but is refused while a
     * completion runs.
     *
     * @throws FilesystemException|UploadException
     */
    public function remove(
        string $id,
    ): void {
        try {
            $lock = $this->openLock($id);
        } catch (UploadNotFoundException) {
            return;
        }

        try {
            if (!$this->tryLock($lock, LOCK_SH, $id)) {
                throw UploadLockedException::forUpload($id);
            }

            $this->discard($id);
        } finally {
            fclose($lock);
        }
    }

    /**
     * @param resource $source
     *
     * @throws FilesystemException|UploadException
     */
    private function copyPart(
        UploadSession $session,
        int $partNumber,
        mixed $source,
    ): void {
        $directory = $this->directory($session->id);
        $expected = $session->partLength($partNumber);
        $marker = $this->open($directory . "/part-$partNumber", 'c+b', $session->id);

        try {
            if (!$this->tryLock($marker, LOCK_EX, $session->id)) {
                throw UploadLockedException::forPart(id: $session->id, partNumber: $partNumber);
            }

            $this->truncate($marker, $directory . "/part-$partNumber");
            $this->copyToData($session, $partNumber, $source, $expected);
            $this->writeAll($marker, '1', $directory . "/part-$partNumber");
            $this->flush($marker, $directory . "/part-$partNumber");
        } finally {
            fclose($marker);
        }
    }

    /**
     * Writes the part into the data file and flushes it, so the marker is
     * only written for bytes that are there. The handle is closed on every
     * path: an exception that is kept alive must not keep the lock alive.
     *
     * @param resource $source
     *
     * @throws FilesystemException|UploadException
     */
    private function copyToData(
        UploadSession $session,
        int $partNumber,
        mixed $source,
        int $expected,
    ): void {
        $path = $this->directory($session->id) . '/data';
        $data = $this->open($path, 'c+b', $session->id);
        $received = 0;

        try {
            $this->seek($data, ($partNumber - 1) * $session->partSize, $path);

            foreach (RangeReader::read($source, $expected, $session->path) as $chunk) {
                $this->writeAll($data, $chunk, $path);
                $received += strlen($chunk);
            }

            $this->flush($data, $path);
        } catch (FileRangeException) {
            throw UploadException::partSizeMismatch(
                session: $session,
                partNumber: $partNumber,
                expected: $expected,
                actual: $received,
            );
        } finally {
            fclose($data);
        }
    }

    /**
     * @param Closure(resource): void $store
     *
     * @throws FilesystemException|UploadException
     */
    private function storeParts(
        UploadSession $session,
        Closure $store,
    ): void {
        $directory = $this->directory($session->id);
        clearstatcache();
        $missing = array_values(array_filter(
            range(1, $session->partCount()),
            fn (int $partNumber): bool => !is_file($directory . "/part-$partNumber")
                || filesize($directory . "/part-$partNumber") === 0,
        ));

        if ($missing !== []) {
            throw UploadException::partsMissing(session: $session, missingParts: $missing);
        }

        $actual = is_file($directory . '/data') ? filesize($directory . '/data') : 0;

        if ($actual !== $session->size) {
            throw $this->failure(
                'complete upload',
                $session->id,
                "the data file has $actual bytes, expected $session->size",
            );
        }

        $handle = $this->open($directory . '/data', 'rb', $session->id);

        try {
            $store($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Renames the upload first (atomic: after it the id is unknown), then
     * deletes the contents. A part still being written goes on into the
     * renamed directory through its open handles and counts for nothing. A
     * delete that cannot finish leaves a .removed directory for a later
     * create() to clear.
     *
     * @throws FilesystemException
     */
    private function discard(
        string $id,
    ): void {
        $directory = $this->directory($id);
        $removed = $directory . '.removed';
        $this->deleteTree($removed);

        try {
            $renamed = rename($directory, $removed, StreamContext::throwing());
        } catch (StreamException $e) {
            throw $this->failure('remove upload', $id, StreamContext::reason($e), $e);
        }

        if (!$renamed) {
            throw $this->failure('remove upload', $id, 'rename returned false');
        }

        $this->deleteTree($removed);
    }

    /**
     * A directory that vanished or cannot be read counts as empty: clearing
     * is best effort and must not stop a new upload.
     *
     * @return list<string>
     */
    private function entries(
        string $directory,
    ): array {
        $entries = ErrorCapture::run($reason, fn (): array|false => scandir($directory));

        return $entries === false ? [] : $entries;
    }

    private function deleteTree(
        string $directory,
    ): void {
        if (
            is_link($directory)
            || !is_dir($directory)
        ) {
            return;
        }

        foreach ($this->entries($directory) as $entry) {
            if (
                $entry === '.'
                || $entry === '..'
            ) {
                continue;
            }

            $path = $directory . '/' . $entry;

            if (
                is_dir($path)
                && !is_link($path)
            ) {
                $this->deleteTree($path);
            } else {
                unlink($path, StreamContext::silent());
            }
        }

        rmdir($directory, StreamContext::silent());
    }

    /**
     * Removes every .removed leftover and every upload idle for more than seven
     * days whose lock is free. Only directories named {valid id} or
     * {valid id}.removed are touched, and a symlink is never followed. A
     * leftover that cannot be removed does not stop the new upload.
     *
     * @throws UploadNotFoundException
     */
    private function clearOldState(): void
    {
        if (!is_dir($this->stateDirectory)) {
            return;
        }

        foreach ($this->entries($this->stateDirectory) as $entry) {
            $path = $this->stateDirectory . '/' . $entry;

            if (
                is_link($path)
                || !is_dir($path)
            ) {
                continue;
            }

            if (preg_match(self::REMOVED_PATTERN, $entry) === 1) {
                $this->deleteTree($path);
            } elseif (preg_match(self::ID_PATTERN, $entry) === 1) {
                $this->discardWhenIdle($entry);
            }
        }
    }

    /**
     * @throws UploadNotFoundException
     */
    private function discardWhenIdle(
        string $id,
    ): void {
        if (!$this->isIdle($id)) {
            return;
        }

        try {
            $lock = $this->openLock($id);
        } catch (FilesystemException) {
            return;
        }

        try {
            if (
                $this->tryLock($lock, LOCK_EX, $id)
                && $this->isIdle($id)
            ) {
                $this->discard($id);
            }
        } catch (FilesystemException) {
            // Cleared by a later create().
        } finally {
            fclose($lock);
        }
    }

    /**
     * A directory without a manifest was never finished: its own age counts.
     *
     * @phpstan-impure Another request can touch the upload between two calls
     * @throws UploadNotFoundException
     */
    private function isIdle(
        string $id,
    ): bool {
        $directory = $this->directory($id);
        $manifestPath = $directory . '/manifest.json';
        clearstatcache(true, $manifestPath);
        clearstatcache(true, $directory);
        // A directory another request has removed in the meantime has no age: it is not idle.
        $modified = ErrorCapture::run(
            $reason,
            fn (): int|false => is_file($manifestPath) ? filemtime($manifestPath) : filemtime($directory),
        );

        return $modified !== false
            && $this->clock->now()->getTimestamp() - $modified > self::MAX_IDLE_SECONDS;
    }

    /**
     * The idle time is the modification time of the manifest, always stamped
     * from the injected clock so a fake clock works.
     *
     * @throws FilesystemException
     */
    private function stamp(
        string $manifestPath,
    ): void {
        ErrorCapture::run(
            $reason,
            fn (): bool => touch($manifestPath, $this->clock->now()->getTimestamp()),
        );

        if ($reason !== null) {
            throw $this->failure('refresh the idle time of', $manifestPath, $reason);
        }

        clearstatcache(true, $manifestPath);
    }

    /**
     * @throws UploadNotFoundException
     */
    private function directory(
        string $id,
    ): string {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw UploadNotFoundException::forId($id);
        }

        return $this->stateDirectory . '/' . $id;
    }

    /**
     * @return resource
     *
     * @throws FilesystemException|UploadNotFoundException
     */
    private function openLock(
        string $id,
    ): mixed {
        return $this->open($this->directory($id) . '/lock', 'rb', $id);
    }

    /**
     * Opens a file of an upload. A file that cannot be opened because the
     * directory is gone means the upload is gone. A file made here is private
     * to its owner.
     *
     * @return resource
     *
     * @throws FilesystemException|UploadNotFoundException
     */
    private function open(
        string $path,
        string $mode,
        string $id,
    ): mixed {
        try {
            $handle = fopen($path, $mode, context: StreamContext::throwing());
        } catch (StreamException $e) {
            throw $this->openFailed($path, $id, StreamContext::reason($e), $e);
        }

        if ($handle === false) {
            throw $this->openFailed($path, $id, StreamContext::lastReason() ?? 'unknown reason');
        }

        if (str_contains($mode, 'c')) {
            $this->restrict($path);
        }

        return $handle;
    }

    /**
     * @throws UploadNotFoundException
     */
    private function openFailed(
        string $path,
        string $id,
        string $reason,
        ?Throwable $previous = null,
    ): FilesystemException {
        if (!is_dir($this->directory($id))) {
            return UploadNotFoundException::forId($id);
        }

        return $this->failure('open', $path, $reason, $previous);
    }

    /**
     * @throws FilesystemException
     */
    private function createFile(
        string $path,
        string $contents,
    ): void {
        try {
            $written = ErrorCapture::run(
                $reason,
                fn (): int|false => file_put_contents($path, $contents, context: StreamContext::throwing()),
            );
        } catch (StreamException $e) {
            throw $this->failure('write', $path, StreamContext::reason($e), $e);
        }

        if ($written !== strlen($contents)) {
            throw $this->failure('write', $path, $reason ?? 'the disk may be full');
        }

        $this->restrict($path);
    }

    /**
     * @throws FilesystemException
     */
    private function restrict(
        string $path,
    ): void {
        $changed = ErrorCapture::run($reason, fn (): bool => chmod($path, 0600));

        if (!$changed) {
            throw $this->failure('restrict the permissions of', $path, $reason ?? 'chmod failed');
        }
    }

    /**
     * @param resource $handle
     *
     * @return bool False when another request holds a conflicting lock
     *
     * @throws FilesystemException
     */
    private function tryLock(
        mixed $handle,
        int $operation,
        string $id,
    ): bool {
        $wouldBlock = 0;
        $locked = ErrorCapture::run(
            $reason,
            function () use ($handle, $operation, &$wouldBlock): bool {
                return flock($handle, $operation | LOCK_NB, $wouldBlock);
            },
        );

        if (
            !$locked
            && $wouldBlock !== 1
        ) {
            throw $this->failure('lock a file of upload', $id, $reason ?? 'flock failed');
        }

        return $locked;
    }

    /**
     * @param resource $handle
     *
     * @throws FilesystemException
     */
    private function truncate(
        mixed $handle,
        string $path,
    ): void {
        if (!ErrorCapture::run($reason, fn (): bool => ftruncate($handle, 0))) {
            throw $this->failure('empty', $path, $reason ?? 'ftruncate failed');
        }
    }

    /**
     * @param resource $handle
     *
     * @throws FilesystemException
     */
    private function seek(
        mixed $handle,
        int $offset,
        string $path,
    ): void {
        if (ErrorCapture::run($reason, fn (): int => fseek($handle, $offset)) !== 0) {
            throw $this->failure('seek in', $path, $reason ?? "offset $offset is out of reach");
        }
    }

    /**
     * A short write (a full disk) is a failure of the server, not of the
     * client: a plain FilesystemException, never an UploadException.
     *
     * @param resource $handle
     *
     * @throws FilesystemException
     */
    private function writeAll(
        mixed $handle,
        string $bytes,
        string $path,
    ): void {
        $written = ErrorCapture::run($reason, fn (): int|false => fwrite($handle, $bytes));

        if ($written !== strlen($bytes)) {
            throw $this->failure('write all bytes to', $path, $reason ?? 'the disk may be full');
        }
    }

    /**
     * @param resource $handle
     *
     * @throws FilesystemException
     */
    private function flush(
        mixed $handle,
        string $path,
    ): void {
        if (!ErrorCapture::run($reason, fn (): bool => fflush($handle))) {
            throw $this->failure('flush', $path, $reason ?? 'fflush failed');
        }
    }

    private function failure(
        string $action,
        string $subject,
        string $reason,
        ?Throwable $previous = null,
    ): FilesystemException {
        return new FilesystemException(
            message: "Cannot $action '$subject': $reason",
            context: "Upload state directory: $this->stateDirectory",
            suggestion: 'Check that the upload state directory exists, is writable by the PHP user and has free space',
            previous: $previous,
        );
    }
}
