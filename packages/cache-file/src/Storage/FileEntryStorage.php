<?php

declare(strict_types=1);

namespace Marko\Cache\File\Storage;

use Marko\Cache\Config\CacheConfig;
use Marko\Cache\Exceptions\TamperedCacheValueException;
use Marko\Cache\File\Exceptions\FileCacheException;
use Marko\Cache\Signer\CacheValueSigner;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Support\ErrorCapture;
use Marko\Core\Support\StreamContext;
use Marko\Core\Time\Durations;
use Psr\Clock\ClockInterface;
use StreamException;
use Time\Duration;

/**
 * Signed entry files in the cache directory: the storage FileCacheDriver and
 * FileLockStore share, including the one locked read-modify-write path
 * (mutateLocked()) behind increment(), add() and the lock store.
 *
 * Keys are not validated here: FileCacheDriver validates cache keys before it
 * calls in, and FileLockStore uses keys cache keys can never take (cache
 * keys may not start with 'lock:'), so locks and cache entries never collide.
 */
readonly class FileEntryStorage
{
    public function __construct(
        private CacheConfig $config,
        private ClockInterface $clock,
        private CacheValueSigner $cacheValueSigner,
    ) {}

    public function path(
        string $key,
    ): string {
        return $this->config->path() . '/' . hash('xxh128', $key) . '.cache';
    }

    /**
     * Read and verify an entry. The HMAC is bound to the key, so an entry whose
     * HMAC does not verify (tampered, corrupted, copied from another key's file,
     * or signed by an older release) is a miss and is deleted, so a planted file
     * can never reach unserialize(). Expiry is not checked here.
     *
     * The entry is read under a shared lock, so a rewrite in progress (which
     * holds an exclusive lock) is never seen half-done. An entry that does not
     * verify is read again under an exclusive lock before it is deleted, so a
     * rewrite that landed in between is never removed.
     *
     * @return array{value: mixed, expires_at: ?int, created_at: int}|null
     *
     * @throws TamperedCacheValueException when no signing key is configured or a previous key is malformed
     */
    public function read(
        string $key,
    ): ?array {
        $filePath = $this->path($key);
        $fh = fopen($filePath, 'rb', false, StreamContext::silent());

        if (!is_resource($fh)) {
            return null;
        }

        try {
            $serialized = $this->readVerified($fh, $filePath, $key);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }

        if ($serialized === null) {
            return null;
        }

        $data = unserialize($serialized);

        if (
            !is_array($data)
            || !array_key_exists('value', $data)
            || !isset($data['created_at'])
        ) {
            return null;
        }

        return $data;
    }

    /**
     * Verify the open entry under a shared lock, so a writer's in-place rewrite
     * (which holds an exclusive lock) is never seen half-done. An entry that
     * still fails verification is deleted only after it was read again under an
     * exclusive lock, so a rewrite that landed in between is never removed.
     *
     * @param resource $fh
     *
     * @throws TamperedCacheValueException when no signing key is configured or a previous key is malformed
     */
    private function readVerified(
        mixed $fh,
        string $filePath,
        string $key,
    ): ?string {
        if (!flock($fh, LOCK_SH)) {
            return null;
        }

        $serialized = $this->unwrapContent($fh, $key);

        if ($serialized !== null) {
            return $serialized;
        }

        if (!flock($fh, LOCK_EX)) {
            return null;
        }

        $serialized = $this->unwrapContent($fh, $key);

        if ($serialized === null) {
            unlink($filePath, StreamContext::silent());
        }

        return $serialized;
    }

    /**
     * @param resource $fh
     *
     * @throws TamperedCacheValueException when no signing key is configured or a previous key is malformed
     */
    private function unwrapContent(
        mixed $fh,
        string $key,
    ): ?string {
        rewind($fh);
        $content = stream_get_contents($fh);

        return $content === false
            ? null
            : $this->cacheValueSigner->unwrap($content, $key);
    }

    /**
     * Write an entry atomically (temp file plus rename).
     *
     * @param array{value: mixed, expires_at: ?int, created_at: int} $data
     *
     * @throws FileCacheException|TamperedCacheValueException
     */
    public function write(
        string $key,
        array $data,
    ): void {
        $this->ensureDirectoryExists();

        $filePath = $this->path($key);
        $tempPath = $filePath . '.tmp.' . uniqid();

        $serialized = $this->cacheValueSigner->wrap(serialize($data), $key);

        // ErrorCapture stays: a short write (full disk) also raises a plain warning
        // that no stream context stops, and it must not skip the exception below.
        try {
            $written = ErrorCapture::run(
                $reason,
                fn (): int|false => file_put_contents($tempPath, $serialized, LOCK_EX, StreamContext::throwing()),
            );
        } catch (StreamException $e) {
            throw FileCacheException::writeFailed(path: $filePath, reason: StreamContext::reason($e), previous: $e);
        }

        if ($written === false) {
            $reason = StreamContext::lastReason() ?? $reason;
            unlink($tempPath, StreamContext::silent());

            throw FileCacheException::writeFailed(path: $filePath, reason: $reason);
        }

        try {
            rename($tempPath, $filePath, StreamContext::throwing());
        } catch (StreamException $e) {
            $reason = StreamContext::reason($e);
            unlink($tempPath, StreamContext::silent());

            throw FileCacheException::writeFailed(path: $filePath, reason: $reason, previous: $e);
        }
    }

    public function delete(
        string $key,
    ): bool {
        $filePath = $this->path($key);

        if (!file_exists($filePath)) {
            return true;
        }

        return unlink($filePath, StreamContext::silent());
    }

    /**
     * Atomic read-modify-write of one entry under an exclusive lock on its file.
     *
     * $mutate receives the current entry, or null when the entry is missing,
     * expired, unsigned or tampered (such an entry is never unserialized). It
     * returns what to do with the entry and the result to return: an entry
     * array writes it, null leaves the file untouched, and false deletes the
     * file. The lock is held from the read to the write or delete, so
     * concurrent callers in other processes run one after another. The lock is
     * released before this returns: it guards one read-modify-write, never
     * longer.
     *
     * @template TResult
     *
     * @param callable(array{value: mixed, expires_at: ?int, created_at: int}|null): array{0: array{value: mixed, expires_at: ?int, created_at: int}|false|null, 1: TResult} $mutate
     *
     * @throws FileCacheException|TamperedCacheValueException
     *
     * @return TResult
     */
    public function mutateLocked(
        string $key,
        callable $mutate,
    ): mixed {
        $this->ensureDirectoryExists();

        $filePath = $this->path($key);
        $fh = $this->openLocked($filePath);

        try {
            $content = stream_get_contents($fh);
            $serialized = ($content !== '' && $content !== false)
                ? $this->cacheValueSigner->unwrap($content, $key)
                : null;
            $data = $serialized !== null ? unserialize($serialized) : null;

            if (
                !is_array($data)
                || !array_key_exists('value', $data)
                || !isset($data['created_at'])
                || $this->isExpired($data)

            ) {
                $data = null;
            }

            [$newData, $result] = $mutate($data);

            if ($newData === false) {
                // Unlinking while holding the lock is safe: a process waiting
                // for this lock sees the file is gone and reopens the path.
                try {
                    unlink($filePath, StreamContext::throwing());
                } catch (StreamException $e) {
                    // Another process may have removed the entry first: that is the goal reached.
                    clearstatcache(true, $filePath);

                    if (
                        file_exists($filePath)
                        || is_link($filePath)
                    ) {
                        throw FileCacheException::deleteFailed(
                            path: $filePath,
                            reason: StreamContext::reason($e),
                            previous: $e,
                        );
                    }
                }
            } elseif ($newData !== null) {
                $envelope = $this->cacheValueSigner->wrap(serialize($newData), $key);

                $written = ErrorCapture::run(
                    $reason,
                    fn (): int|false => (ftruncate($fh, 0) && rewind($fh))
                        ? fwrite($fh, $envelope)
                        : false,
                );

                if ($written !== strlen($envelope)) {
                    throw FileCacheException::writeFailed(
                        path: $filePath,
                        reason: $reason ?? StreamContext::lastReason(),
                    );
                }
            }
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }

        return $result;
    }

    /**
     * @throws InvalidDurationException
     *
     * @return array{value: mixed, expires_at: ?int, created_at: int}
     */
    public function newEntry(
        mixed $value,
        Duration $ttl,
    ): array {
        $now = $this->clock->now()->getTimestamp();
        $seconds = Durations::toSeconds($ttl);

        return [
            'value' => $value,
            'expires_at' => $seconds > 0 ? $now + $seconds : null,
            'created_at' => $now,
        ];
    }

    /**
     * @param array{value: mixed, expires_at: ?int, created_at: int} $data
     */
    public function isExpired(
        array $data,
    ): bool {
        if ($data['expires_at'] === null) {
            return false;
        }

        return $this->clock->now()->getTimestamp() > $data['expires_at'];
    }

    /**
     * Open the entry's file and take an exclusive lock on it.
     *
     * A file that was unlinked or replaced while this process waited for the
     * lock (by delete(), an expired-entry cleanup, a locked delete or set()) is
     * no longer the entry, and a write to it would be lost, so the open and
     * lock are retried on the file now at the path.
     *
     * @throws FileCacheException
     *
     * @return resource
     */
    private function openLocked(
        string $filePath,
    ): mixed {
        while (true) {
            try {
                $fh = fopen($filePath, 'c+', false, StreamContext::throwing());
            } catch (StreamException $e) {
                throw FileCacheException::openFailed(path: $filePath, reason: StreamContext::reason($e), previous: $e);
            }

            if (!is_resource($fh)) {
                throw FileCacheException::openFailed(path: $filePath, reason: StreamContext::lastReason());
            }

            if (!ErrorCapture::run($reason, fn (): bool => flock($fh, LOCK_EX))) {
                fclose($fh);

                throw FileCacheException::lockFailed(path: $filePath, reason: $reason);
            }

            $stat = fstat($fh);

            if (
                $stat !== false
                && $stat['nlink'] > 0
            ) {
                return $fh;
            }

            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /**
     * Creates the cache directory only when it is missing, so the common case
     * (it already exists) never calls mkdir(). A concurrent creator winning the
     * race is fine: mkdir() fails but the directory then exists.
     *
     * @throws FileCacheException
     */
    private function ensureDirectoryExists(): void
    {
        $path = $this->config->path();

        if (is_dir($path)) {
            return;
        }

        try {
            mkdir($path, 0755, true, StreamContext::throwing());
        } catch (StreamException $e) {
            if (!is_dir($path)) {
                throw FileCacheException::directoryNotCreatable(
                    path: $path,
                    reason: StreamContext::reason($e),
                    previous: $e,
                );
            }
        }
    }
}
