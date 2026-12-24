<?php

declare(strict_types=1);

namespace Marko\Session\File\Handler;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Path\ProjectPaths;
use Marko\Core\Support\StreamContext;
use Marko\Core\Time\Durations;
use Marko\Session\Config\SessionConfig;
use Marko\Session\Contracts\SessionHandlerInterface;
use Marko\Session\File\Exceptions\InsecureSessionPathException;
use Marko\Session\File\Exceptions\SessionWriteException;
use Marko\Session\SessionIdGenerator;
use Psr\Clock\ClockInterface;
use Random\RandomException;
use StreamException;

readonly class FileSessionHandler implements SessionHandlerInterface
{
    private string $path;

    /**
     * @throws InsecureSessionPathException
     */
    public function __construct(
        private SessionConfig $config,
        private ClockInterface $clock,
        ProjectPaths $paths,
        private SessionIdGenerator $sessionIdGenerator,
    ) {
        $raw = $config->path;

        if (str_contains($raw, '://')) {
            $this->path = $raw;

            return;
        }

        // Resolve against the project root, never getcwd(): FPM, CGI and
        // mod_php chdir into public/ before running the front controller.
        $path = $paths->resolve($raw);

        if ($paths->isInsidePublicDirectory($raw)) {
            throw InsecureSessionPathException::insidePublicDirectory(
                path: ProjectPaths::normalize($path),
                publicDirectory: $paths->publicDirectory(),
            );
        }

        $this->path = $path;
    }

    /**
     * @throws SessionWriteException
     */
    public function open(
        string $path,
        string $name,
    ): bool {
        if (!is_dir($this->path)) {
            try {
                mkdir($this->path, 0700, true, StreamContext::throwing());
            } catch (StreamException $e) {
                // Another request may have created the directory first.
                if (!is_dir($this->path)) {
                    throw SessionWriteException::directoryNotCreatable(
                        path: $this->path,
                        reason: StreamContext::reason($e),
                        previous: $e,
                    );
                }
            }
        }

        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(
        string $id,
    ): string|false {
        $path = $this->getPath($id);

        if (!file_exists($path)) {
            return '';
        }

        $handle = fopen($path, 'r', context: StreamContext::silent());

        if ($handle === false) {
            // Removed by garbage collection or a logout since the check above:
            // that is a missing session, not a read failure.
            clearstatcache(true, $path);

            return file_exists($path) ? false : '';
        }

        try {
            flock($handle, LOCK_SH);
            clearstatcache(true, $path);

            // The open handle alone proves nothing: on POSIX it keeps working
            // after the file was removed while this request waited for the lock.
            if (!is_file($path)) {
                return '';
            }

            $data = stream_get_contents($handle);

            return $data !== false ? $data : '';
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @throws SessionWriteException
     */
    public function write(
        string $id,
        string $data,
    ): bool {
        $path = $this->getPath($id);

        $handle = fopen($path, 'c', context: StreamContext::silent());

        if ($handle === false) {
            return false;
        }

        try {
            flock($handle, LOCK_EX);

            return $this->replacePayload($handle, $path, $data);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Replace the payload of a session that still exists. Returns false and
     * creates nothing when the session is gone.
     *
     * @throws SessionWriteException
     */
    public function update(
        string $id,
        string $data,
    ): bool {
        $path = $this->getPath($id);

        $handle = $this->openExisting($path);

        if ($handle === false) {
            return false;
        }

        try {
            flock($handle, LOCK_EX);
            clearstatcache(true, $path);

            // The open handle alone proves nothing: on POSIX it keeps working
            // after the file was removed.
            if (!is_file($path)) {
                return false;
            }

            return $this->replacePayload($handle, $path, $data);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Rewrite the payload through a handle that holds the exclusive lock and
     * stamp the mtime before the lock is released.
     *
     * @param resource $handle
     * @throws SessionWriteException
     */
    private function replacePayload(
        $handle,
        string $path,
        string $data,
    ): bool {
        chmod($path, 0600);

        if (!ftruncate($handle, 0)) {
            throw SessionWriteException::truncateFailed($path);
        }

        $expected = strlen($data);
        $written = fwrite($handle, $data);

        if (
            $written === false
            || $written !== $expected
        ) {
            throw SessionWriteException::partialWrite(
                path: $path,
                written: $written === false ? 0 : $written,
                expected: $expected,
            );
        }

        // Stamp the mtime with the injected clock so validateId(), gc() and
        // updateTimestamp() all measure age against one time source.
        return touch($path, $this->clock->now()->getTimestamp());
    }

    public function destroy(
        string $id,
    ): bool {
        $path = $this->getPath($id);

        if (!file_exists($path)) {
            return true;
        }

        $handle = fopen($path, 'r+', context: StreamContext::silent());

        if ($handle === false) {
            return $this->removeFile($path);
        }

        try {
            flock($handle, LOCK_EX);

            return $this->removeFile($path);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function removeFile(
        string $path,
    ): bool {
        if (unlink($path, StreamContext::silent())) {
            return true;
        }

        // Another request may have removed the file first.
        clearstatcache(true, $path);

        return !file_exists($path);
    }

    public function gc(
        int $max_lifetime,
    ): int|false {
        $count = 0;
        $expireTime = $this->clock->now()->getTimestamp() - $max_lifetime;

        $files = glob($this->path . '/sess_*');

        if ($files === false) {
            return false;
        }

        foreach ($files as $file) {
            // Another request may have removed the file since glob() listed
            // it; a stale stat cache entry would hide that.
            clearstatcache(true, $file);

            if (!is_file($file)) {
                continue;
            }

            $mtime = filemtime($file);

            if (
                $mtime !== false
                && $mtime < $expireTime
                && $this->removeExpired($file, $expireTime)
            ) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Remove an expired session file while holding its lock, unless a request
     * refreshed it while this one waited for the lock.
     */
    private function removeExpired(
        string $file,
        int $expireTime,
    ): bool {
        $handle = fopen($file, 'r+', context: StreamContext::silent());

        if ($handle === false) {
            return unlink($file, StreamContext::silent());
        }

        try {
            flock($handle, LOCK_EX);
            $stat = fstat($handle);

            if (
                $stat === false
                || $stat['mtime'] >= $expireTime
            ) {
                return false;
            }

            return unlink($file, StreamContext::silent());
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Create a new session id with the shared session id generator.
     *
     * @throws RandomException
     */
    public function create_sid(): string
    {
        return $this->sessionIdGenerator->generate();
    }

    /**
     * A session is known when its file exists and was last touched within
     * the configured lifetime, measured with the injected clock.
     *
     * @throws InvalidDurationException
     */
    public function validateId(
        string $id,
    ): bool {
        $path = $this->getPath($id);

        // The stat cache survives across requests in a long-running worker;
        // a stale entry could resurrect a file another process removed.
        clearstatcache(true, $path);

        if (!is_file($path)) {
            return false;
        }

        $mtime = filemtime($path);
        $expiresBefore = $this->clock->now()->getTimestamp() - Durations::toSeconds($this->config->lifetime);

        return $mtime !== false
            && $mtime >= $expiresBefore;
    }

    /**
     * Slide the expiry of an existing session forward without rewriting its
     * payload. A missing file is left missing: this never creates a session.
     *
     * @throws SessionWriteException
     */
    public function updateTimestamp(
        string $id,
        string $data,
    ): bool {
        $path = $this->getPath($id);

        $handle = $this->openExisting($path);

        if ($handle === false) {
            return true;
        }

        try {
            flock($handle, LOCK_EX);
            clearstatcache(true, $path);

            if (!is_file($path)) {
                return true;
            }

            return touch($path, $this->clock->now()->getTimestamp());
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Open an existing session file for locking without ever creating it.
     * Returns false when the file does not exist.
     *
     * @return resource|false
     * @throws SessionWriteException
     */
    private function openExisting(
        string $path,
    ) {
        $handle = fopen($path, 'r+', context: StreamContext::silent());

        if ($handle !== false) {
            return $handle;
        }

        clearstatcache(true, $path);

        if (!file_exists($path)) {
            return false;
        }

        throw SessionWriteException::notOpenable($path);
    }

    private function getPath(
        string $id,
    ): string {
        return $this->path . '/sess_' . $id;
    }
}
