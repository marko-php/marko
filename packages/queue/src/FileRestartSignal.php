<?php

declare(strict_types=1);

namespace Marko\Queue;

use Marko\Core\Path\ProjectPaths;
use Marko\Core\Support\ErrorCapture;
use Marko\Core\Support\StreamContext;
use Marko\Queue\Exceptions\QueueException;
use StreamException;

/**
 * Restart signal kept in the file named by queue.restart_signal.
 *
 * A relative path is resolved against the project root. Every worker that should restart must see the
 * same file, so this suits workers on one host or on hosts that share the filesystem; bind another
 * RestartSignalInterface implementation for hosts that share nothing.
 */
class FileRestartSignal implements RestartSignalInterface
{
    private readonly string $path;

    public function __construct(
        QueueConfig $config,
        ProjectPaths $paths,
    ) {
        $path = $config->restartSignal();

        // Resolve against the project root, never getcwd(), which depends on where the command was started
        $this->path = $paths->resolve($path);
    }

    /**
     * Write a new random token to a temp file beside the signal file, then rename it over the signal
     * file, so a worker never reads a half-written token.
     *
     * @throws QueueException When the directory cannot be created or the file cannot be written
     */
    public function request(): void
    {
        $this->ensureDirectoryExists();

        $temp = $this->path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $token = bin2hex(random_bytes(16));

        try {
            // The wrapper stays: a short write (full disk) raises a plain warning no stream context stops
            $written = ErrorCapture::run(
                $warning,
                fn (): int|false => file_put_contents($temp, $token, context: StreamContext::throwing()),
            );
        } catch (StreamException $e) {
            $this->removeTemp($temp);

            throw QueueException::restartSignalNotWritable(
                path: $this->path,
                reason: StreamContext::reason($e),
                previous: $e,
            );
        }

        if ($written !== strlen($token)) {
            // Read the reason before removeTemp(), whose silent context clears it
            $reason = StreamContext::lastReason() ?? $warning ?? 'The temp file was not written.';
            $this->removeTemp($temp);

            throw QueueException::restartSignalNotWritable(path: $this->path, reason: $reason);
        }

        try {
            rename($temp, $this->path, StreamContext::throwing());
        } catch (StreamException $e) {
            $this->removeTemp($temp);

            throw QueueException::restartSignalNotWritable(
                path: $this->path,
                reason: StreamContext::reason($e),
                previous: $e,
            );
        }
    }

    /**
     * @throws QueueException When the signal file exists but cannot be read
     */
    public function current(): ?string
    {
        if (!is_file($this->path)) {
            return null;
        }

        try {
            $token = file_get_contents($this->path, context: StreamContext::throwing());
        } catch (StreamException $e) {
            // A signal file that vanished after the guard is the same as no signal
            clearstatcache(true, $this->path);

            if (!is_file($this->path)) {
                return null;
            }

            throw QueueException::restartSignalNotReadable(
                path: $this->path,
                reason: StreamContext::reason($e),
                previous: $e,
            );
        }

        if ($token === false) {
            throw QueueException::restartSignalNotReadable(
                path: $this->path,
                reason: StreamContext::lastReason() ?? 'The file could not be read.',
            );
        }

        $token = trim($token);

        return $token === '' ? null : $token;
    }

    /**
     * @throws QueueException
     */
    private function ensureDirectoryExists(): void
    {
        $directory = dirname($this->path);

        if (is_dir($directory)) {
            return;
        }

        // A concurrent creator winning the race is fine: mkdir() throws but the directory then exists
        try {
            mkdir($directory, 0755, true, StreamContext::throwing());
        } catch (StreamException $e) {
            if (!is_dir($directory)) {
                throw QueueException::restartSignalNotWritable(
                    path: $this->path,
                    reason: StreamContext::reason($e),
                    previous: $e,
                );
            }
        }
    }

    private function removeTemp(
        string $temp,
    ): void {
        if (is_file($temp)) {
            unlink($temp, StreamContext::silent());
        }
    }
}
