<?php

declare(strict_types=1);

namespace Marko\Log\File\Handler;

use Marko\Core\Support\ErrorCapture;
use Marko\Core\Support\StreamContext;
use Marko\Log\Contracts\LogFormatterInterface;
use Marko\Log\Contracts\LogHandlerInterface;
use Marko\Log\Exceptions\LogWriteException;
use Marko\Log\File\Rotation\RotationStrategyInterface;
use Marko\Log\LogRecord;
use Marko\Log\LogRetention;
use StreamException;

/**
 * Appends each record to a per-channel file in the log directory, named by the rotation strategy.
 * New log files get $fileMode and a newly created log directory gets $dirMode (owner-only by default).
 */
readonly class FileLogHandler implements LogHandlerInterface
{
    public function __construct(
        private string $path,
        private LogFormatterInterface $formatter,
        private RotationStrategyInterface $rotation,
        private int $fileMode = 0600,
        private int $dirMode = 0700,
        private ?LogRetention $retention = null,
    ) {}

    /**
     * @throws LogWriteException
     */
    public function handle(
        LogRecord $record,
    ): void {
        $this->ensureDirectoryExists();

        $filePath = $this->rotation->getCurrentPath($this->path, $record->channel);
        $line = $this->formatter->format($record);

        $this->ensureFileExists($filePath, $record->channel);

        // A short write (full disk) raises a plain warning no stream context stops, so capture it too.
        try {
            $result = ErrorCapture::run(
                $warning,
                fn (): int|false => file_put_contents(
                    $filePath,
                    $line,
                    FILE_APPEND | LOCK_EX,
                    StreamContext::throwing(),
                ),
            );
        } catch (StreamException $e) {
            throw LogWriteException::forPath($filePath, StreamContext::reason($e), $e);
        }

        if ($result === false) {
            throw LogWriteException::forPath($filePath, StreamContext::lastReason() ?? $warning ?? '');
        }
    }

    /**
     * The file is created empty and restricted before any record is written, so log content is never
     * readable under the process umask's default (typically world-readable 0644) mode.
     *
     * @throws LogWriteException
     */
    private function ensureFileExists(
        string $filePath,
        string $channel,
    ): void {
        if (is_file($filePath)) {
            return;
        }

        if (!touch($filePath)) {
            throw LogWriteException::forPath($filePath, 'could not create the log file');
        }

        if (!chmod($filePath, $this->fileMode)) {
            throw LogWriteException::forPath($filePath, sprintf('could not set mode 0%o', $this->fileMode));
        }

        $this->deleteExpiredFiles($filePath, $channel);
    }

    /**
     * Deletes the expired files of the channel that sit next to the file that was just started.
     */
    private function deleteExpiredFiles(
        string $filePath,
        string $channel,
    ): void {
        if ($this->retention === null) {
            return;
        }

        $directory = dirname($filePath);

        foreach ($this->listDirectory($directory) as $name) {
            $file = $directory . '/' . $name;

            // By base name: the new file's own modification time is real time, and the path may carry a trailing slash.
            if (
                $name !== basename($filePath)
                && $this->rotation->ownsFile($file, $channel)
                && $this->retention->isExpired($file)
            ) {
                $this->deleteExpiredFile($file);
            }
        }
    }

    /**
     * @return list<string> The entry names, or none when the directory cannot be listed (reported, never thrown)
     */
    private function listDirectory(
        string $directory,
    ): array {
        try {
            $names = scandir($directory, context: StreamContext::throwing());
            $reason = StreamContext::lastReason() ?? 'scandir() failed';
        } catch (StreamException $e) {
            $names = false;
            $reason = StreamContext::reason($e);
        }

        if ($names === false) {
            error_log("marko/log-file: could not list the log directory '$directory': $reason");

            return [];
        }

        return $names;
    }

    /**
     * A failed deletion is reported and never stops the log write.
     */
    private function deleteExpiredFile(
        string $file,
    ): void {
        try {
            $deleted = unlink($file, StreamContext::throwing());
            $reason = $deleted ? null : (StreamContext::lastReason() ?? 'unlink() failed');
        } catch (StreamException $e) {
            $reason = StreamContext::reason($e);
        }

        if ($reason === null) {
            return;
        }

        // Several processes start the same daily file at midnight, so a file that is gone is not a failure.
        clearstatcache(true, $file);

        if (
            !file_exists($file)
            && !is_link($file)
        ) {
            return;
        }

        error_log("marko/log-file: could not delete the expired log file '$file': $reason");
    }

    /**
     * @throws LogWriteException
     */
    private function ensureDirectoryExists(): void
    {
        if (is_dir($this->path)) {
            if (!is_writable($this->path)) {
                throw LogWriteException::directoryNotWritable($this->path);
            }

            return;
        }

        try {
            mkdir($this->path, $this->dirMode, true, StreamContext::throwing());
        } catch (StreamException $e) {
            // Another process may have created the directory first.
            if (!is_dir($this->path)) {
                throw LogWriteException::directoryNotWritable($this->path, StreamContext::reason($e), $e);
            }
        }

        // mkdir() is filtered by the umask; chmod applies the configured mode exactly.
        if (!chmod($this->path, $this->dirMode)) {
            throw LogWriteException::directoryNotWritable($this->path);
        }
    }
}
