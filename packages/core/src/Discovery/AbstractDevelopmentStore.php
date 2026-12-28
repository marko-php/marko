<?php

declare(strict_types=1);

namespace Marko\Core\Discovery;

use JsonException;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Path\ProjectPaths;
use Marko\Core\Support\ErrorCapture;
use Marko\Core\Support\StreamContext;
use Random\RandomException;
use StreamException;

/**
 * A JSON file (never included as PHP) that a development boot keeps in storage/cache/ for the
 * next one. It is written atomically. A problem with the store never stops a boot; it is
 * reported with error_log(). clear() is the exception, and throws when it cannot remove the file.
 */
abstract class AbstractDevelopmentStore
{
    public function __construct(
        protected readonly ProjectPaths $projectPaths,
    ) {}

    abstract public function path(): string;

    /**
     * Remove the store file; nothing to do when there is none. A command calls this, not a boot,
     * so a failure throws.
     *
     * @throws DiscoveryCacheException When the store exists and cannot be removed
     */
    public function clear(): void
    {
        $path = $this->path();

        if (!file_exists($path)) {
            return;
        }

        try {
            unlink($path, StreamContext::throwing());
        } catch (StreamException $e) {
            // Another process may have removed it first
            clearstatcache(true, $path);

            if (file_exists($path)) {
                throw DiscoveryCacheException::notWritable(
                    path: $path,
                    reason: StreamContext::reason($e),
                    previous: $e,
                );
            }
        }
    }

    /**
     * The decoded store file. A missing store, one of another version and a corrupt one (which is
     * reported) give null. The rest of its shape is for the caller to validate.
     *
     * @return array<mixed>|null
     */
    protected function readData(
        int $version,
    ): ?array {
        clearstatcache(true, $this->path());

        if (!file_exists($this->path())) {
            return null;
        }

        try {
            $contents = file_get_contents($this->path(), false, StreamContext::throwing());
            $reason = StreamContext::lastReason();
        } catch (StreamException $e) {
            return $this->corrupt(StreamContext::reason($e));
        }

        // An I/O error after the open returns a short string without throwing
        if (
            $contents === false
            || $reason !== null
        ) {
            return $this->corrupt($reason ?? 'no reason was given');
        }

        try {
            $data = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $this->corrupt($e->getMessage());
        }

        if (!is_array($data)) {
            return $this->corrupt('it is not an object');
        }

        if (!is_int($data['version'] ?? null)) {
            return $this->corrupt("'version' must be an integer");
        }

        return $data['version'] === $version
            ? $data
            : null;
    }

    /**
     * Report a store that cannot be used; the boot goes on without it.
     */
    protected function corrupt(
        string $reason,
    ): null {
        $this->report('could not be read', $reason);

        return null;
    }

    /**
     * Encode the data and write the store. A failure is reported, never thrown.
     *
     * @param array<string, mixed> $data
     */
    protected function writeData(
        array $data,
    ): void {
        try {
            $this->write(json_encode($data, JSON_THROW_ON_ERROR));
        } catch (StreamException $e) {
            $this->report('could not be written', StreamContext::reason($e));
        } catch (JsonException | RandomException $e) {
            $this->report('could not be written', $e->getMessage());
        }
    }

    /**
     * A path as the store file keeps it: relative to the project root when it is inside it, so
     * the same project under another root can use the entry. No separator is rewritten, because
     * the records are looked up by the exact string.
     */
    protected function storedPath(
        string $path,
    ): string {
        $prefix = $this->projectPaths->base . '/';

        if (!str_starts_with($path, $prefix)) {
            return $path;
        }

        $relative = substr($path, strlen($prefix));

        // A root given with a trailing slash leaves "/...", which would read back as another file
        return ProjectPaths::isAbsolute($relative)
            ? $path
            : $relative;
    }

    /**
     * The path of this project that a path of the store file stands for; the reverse of storedPath().
     */
    protected function projectPath(
        string $stored,
    ): string {
        return $this->projectPaths->resolve($stored);
    }

    /**
     * Create the store's directory.
     *
     * @throws StreamException
     */
    protected function createDirectory(
        string $directory,
    ): void {
        mkdir($directory, 0755, true, StreamContext::throwing());
    }

    /**
     * What a report calls this store.
     */
    abstract protected function label(): string;

    /**
     * Write the store atomically: a temp file in the same directory, then rename().
     *
     * @throws RandomException|StreamException
     */
    private function write(
        string $content,
    ): void {
        $directory = dirname($this->path());

        if (!is_dir($directory)) {
            try {
                $this->createDirectory($directory);
            } catch (StreamException $e) {
                // Another process may have created it first
                if (!is_dir($directory)) {
                    throw $e;
                }
            }
        }

        // Named after the store: .discovery_development_<random>.tmp
        $prefix = '.' . str_replace('-', '_', basename($this->path(), '.json')) . '_';
        $temporaryPath = $directory . '/' . $prefix . bin2hex(random_bytes(8)) . '.tmp';
        try {
            // A full disk raises a plain warning that no stream context stops, so ErrorCapture catches it
            $written = ErrorCapture::run(
                $reason,
                fn (): int|false => file_put_contents($temporaryPath, $content, context: StreamContext::throwing()),
            );

            if ($written === false) {
                $this->report('could not be written', StreamContext::lastReason() ?? $reason ?? 'no reason was given');

                return;
            }

            rename($temporaryPath, $this->path(), StreamContext::throwing());
        } finally {
            // Still there only when the write or the rename failed
            if (is_file($temporaryPath)) {
                unlink($temporaryPath, StreamContext::silent());
            }
        }
    }

    private function report(
        string $failure,
        string $reason,
    ): void {
        error_log("Marko {$this->label()} '{$this->path()}' $failure: $reason");
    }
}
