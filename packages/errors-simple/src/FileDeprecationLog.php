<?php

declare(strict_types=1);

namespace Marko\ErrorsSimple;

use Marko\Core\Path\ProjectPaths;
use Marko\Core\Support\ErrorCapture;
use Marko\Core\Support\StreamContext;
use Marko\Errors\Contracts\DeprecationLogInterface;
use Marko\Errors\ErrorReport;
use RuntimeException;
use StreamException;
use Throwable;

/**
 * Writes each distinct deprecation once to storage/deprecations.log in the project.
 */
class FileDeprecationLog implements DeprecationLogInterface
{
    private const string FILE = 'storage/deprecations.log';

    // A message holding a changing value (an id, a time) is a new entry each time, so the file stops here
    private const int MAX_ENTRIES = 1000;

    /**
     * @var array<string, true> The identities of the deprecations this process knows are recorded
     */
    private array $seen = [];

    private bool $loaded = false;

    private bool $full = false;

    private bool $failureReported = false;

    public function __construct(
        private readonly ProjectPaths $projectPaths,
    ) {}

    public function record(
        ErrorReport $report,
    ): void {
        if ($this->full) {
            return;
        }

        $identity = $this->identity($report);

        if (isset($this->seen[$identity])) {
            return;
        }

        $path = $this->projectPaths->resolve(self::FILE);

        try {
            if (!$this->loaded) {
                $this->load($path);
            }

            if (
                !$this->full
                && !isset($this->seen[$identity])
            ) {
                $this->append($path, $identity, $report->timestamp->format(DATE_ATOM));
            }
        } catch (Throwable $e) {
            // This runs inside PHP's error handler, so nothing may escape
            $this->reportFailure($path, $e);

            return;
        }

        $this->seen[$identity] = true;
    }

    private function identity(
        ErrorReport $report,
    ): string {
        // One line per entry, so a message cannot forge one. No /u flag: invalid UTF-8 must not fail the match
        $message = (string) preg_replace('/[\x00-\x20\x7F]+/', ' ', $report->message);
        $file = $this->relativePath($report->file);

        return "$message in $file:$report->line";
    }

    private function relativePath(
        string $file,
    ): string {
        // PHP reports real paths, while the base may go through a symlink (a release link, /var on macOS)
        foreach ([$this->projectPaths->base, realpath($this->projectPaths->base)] as $base) {
            if (
                $base !== false
                && str_starts_with($file, $base . '/')
            ) {
                return substr($file, strlen($base) + 1);
            }
        }

        return $file;
    }

    /**
     * Remembers every entry the file already has, so the file is read once per process.
     *
     * @throws RuntimeException|StreamException
     */
    private function load(
        string $path,
    ): void {
        // Read without a lock, so requests with a known deprecation do not wait for each other
        if (is_file($path)) {
            $contents = $this->read($path);

            foreach (explode("\n", $contents) as $line) {
                $this->seen[$this->entryIdentity($line)] = true;
            }

            // More lines than the cap means the "log is full" line is there. At the cap, append() still has to write it
            $this->full = substr_count($contents, "\n") > self::MAX_ENTRIES;
        }

        $this->loaded = true;
    }

    /**
     * @throws RuntimeException|StreamException
     */
    private function read(
        string $path,
    ): string {
        return $this->attempt(fn (): string|false => file_get_contents($path, context: StreamContext::throwing()));
    }

    /**
     * @throws RuntimeException|StreamException
     */
    private function append(
        string $path,
        string $identity,
        string $time,
    ): void {
        $this->createDirectory(dirname($path));
        $this->createFile($path);

        $handle = $this->attempt(fn () => fopen($path, 'a+b', context: StreamContext::throwing()));

        try {
            // Where locking is not supported (some network mounts) append anyway: a duplicate line is harmless
            ErrorCapture::run($lockWarning, fn (): bool => flock($handle, LOCK_EX));
            rewind($handle);
            $contents = $this->attempt(fn (): string|false => stream_get_contents($handle));

            // Another process may have written it since the unlocked read
            if ($this->has($contents, $identity)) {
                return;
            }

            $entries = substr_count($contents, "\n");

            if ($entries < self::MAX_ENTRIES) {
                $this->write($handle, "[$time] $identity\n");
            }

            if ($entries === self::MAX_ENTRIES) {
                $this->write($handle, sprintf(
                    '[%s] The deprecation log is full (%d entries), so later deprecations are not recorded. '
                        . "Fix the listed ones and delete this file.\n",
                    $time,
                    self::MAX_ENTRIES,
                ));
            }

            $this->full = $entries >= self::MAX_ENTRIES;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @throws StreamException
     */
    private function createDirectory(
        string $directory,
    ): void {
        if (is_dir($directory)) {
            return;
        }

        try {
            mkdir($directory, 0755, true, StreamContext::throwing());
        } catch (StreamException $e) {
            // Another process may have created the directory first
            if (!is_dir($directory)) {
                throw $e;
            }
        }
    }

    /**
     * @throws RuntimeException|StreamException
     */
    private function createFile(
        string $path,
    ): void {
        // An existing file may belong to another user, so its mode is left alone
        if (is_file($path)) {
            return;
        }

        $this->attempt(fn (): bool => touch($path));
        $this->attempt(fn (): bool => chmod($path, 0600));
    }

    /**
     * @param resource $handle
     *
     * @throws RuntimeException
     */
    private function write(
        mixed $handle,
        string $line,
    ): void {
        // A short write (full disk) returns fewer bytes than asked for
        $written = ErrorCapture::run($reason, fn (): int|false => fwrite($handle, $line));

        if ($written !== strlen($line)) {
            throw new RuntimeException($reason ?? 'only part of the line was written');
        }
    }

    /**
     * Runs a call that reports failure by returning false or raising a warning.
     *
     * @template T
     *
     * @param callable(): (T|false) $operation
     *
     * @return T
     *
     * @throws RuntimeException|StreamException
     */
    private function attempt(
        callable $operation,
    ): mixed {
        $result = ErrorCapture::run($reason, $operation);

        if (
            $result === false
            || $reason !== null
        ) {
            throw new RuntimeException($reason ?? 'the call returned false');
        }

        return $result;
    }

    private function has(
        string $contents,
        string $identity,
    ): bool {
        // Whole entries: one deprecation's text can be the end of another's
        return array_any(
            explode("\n", $contents),
            fn (string $line): bool => $this->entryIdentity($line) === $identity,
        );
    }

    private function entryIdentity(
        string $line,
    ): string {
        return (string) preg_replace('/^\[[^\]]*\] /', '', $line);
    }

    private function reportFailure(
        string $path,
        Throwable $failure,
    ): void {
        if ($this->failureReported) {
            return;
        }

        $this->failureReported = true;
        $reason = $failure instanceof StreamException
            ? StreamContext::reason($failure)
            : $failure->getMessage();

        error_log("marko/errors-simple: could not write the deprecation log '$path': $reason");
    }
}
