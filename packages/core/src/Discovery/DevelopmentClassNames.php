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
 * Keeps class names between development requests, so an unchanged file is not parsed again.
 *
 * load() seeds ParsedFiles from a JSON file (never included as PHP) and save() writes the
 * record back. Call both on one instance: save() compares against what load() read.
 * Neither throws; a store that cannot be used is reported with error_log().
 */
class DevelopmentClassNames
{
    /** Raise when the parser changes what it finds, so names stored by an older Marko are dropped */
    private const int VERSION = 1;

    /** @var array<string, array{modifiedTime: int, size: int, classNames: list<string>}> the store file as load() read it */
    private array $stored = [];

    public function __construct(
        private readonly ProjectPaths $projectPaths,
    ) {}

    public function path(): string
    {
        return $this->projectPaths->resolve('storage/cache/discovery-development.json');
    }

    public function load(): void
    {
        $this->stored = $this->read();
        clearstatcache();

        foreach ($this->stored as $path => $entry) {
            if (
                !is_file($path)
                || filemtime($path) !== $entry['modifiedTime']
                || filesize($path) !== $entry['size']
            ) {
                continue;
            }

            ParsedFiles::seed(new ParsedFile(
                $path,
                $entry['modifiedTime'],
                $entry['size'],
                $entry['classNames'],
                null,
            ));
        }
    }

    public function save(): void
    {
        $files = array_map(
            fn (ParsedFile $file): array => [
                'modifiedTime' => $file->modifiedTime,
                'size' => $file->size,
                'classNames' => $file->classNames,
            ],
            ParsedFiles::all(),
        );
        ksort($files);
        ksort($this->stored);

        if ($files === $this->stored) {
            return;
        }

        try {
            $this->write(json_encode(['version' => self::VERSION, 'files' => $files], JSON_THROW_ON_ERROR));
        } catch (StreamException $e) {
            $this->report('could not be written', StreamContext::reason($e));
        } catch (JsonException | RandomException $e) {
            $this->report('could not be written', $e->getMessage());
        }
    }

    /**
     * Remove the store. A command calls this, not a boot, so a failure throws.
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

        $temporaryPath = $directory . '/.discovery_development_' . bin2hex(random_bytes(8)) . '.tmp';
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
     * The entries of the store file, all of them validated. A missing store, one of another version
     * and a corrupt one (which is reported) have none.
     *
     * @return array<string, array{modifiedTime: int, size: int, classNames: list<string>}>
     */
    private function read(): array
    {
        clearstatcache(true, $this->path());

        if (!file_exists($this->path())) {
            return [];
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

        if ($data['version'] !== self::VERSION) {
            return [];
        }

        if (!is_array($data['files'] ?? null)) {
            return $this->corrupt("'files' must be an object");
        }

        foreach ($data['files'] as $path => $entry) {
            if (!$this->isValidEntry($path, $entry)) {
                return $this->corrupt("the entry '$path' has the wrong shape");
            }
        }

        return $data['files'];
    }

    private function isValidEntry(
        int|string $path,
        mixed $entry,
    ): bool {
        return is_string($path)
            && is_array($entry)
            && is_int($entry['modifiedTime'] ?? null)
            && is_int($entry['size'] ?? null)
            && is_array($entry['classNames'] ?? null)
            && array_is_list($entry['classNames'])
            && array_all($entry['classNames'], is_string(?));
    }

    /**
     * Report a store that cannot be used; the boot goes on and parses live.
     *
     * @return array{}
     */
    private function corrupt(
        string $reason,
    ): array {
        $this->report('could not be read', $reason);

        return [];
    }

    private function report(
        string $failure,
        string $reason,
    ): void {
        error_log("Marko development discovery store '{$this->path()}' $failure: $reason");
    }
}
