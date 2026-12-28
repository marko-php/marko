<?php

declare(strict_types=1);

namespace Marko\Core\Discovery;

/**
 * Keeps class names between development requests, so an unchanged file is not parsed again.
 *
 * load() seeds ParsedFiles from a JSON file (never included as PHP) and save() writes the
 * record back. Call both on one instance: save() compares against what load() read.
 * Neither throws; a store that cannot be used is reported with error_log().
 */
class DevelopmentClassNames extends AbstractDevelopmentStore
{
    /**
     * Raise when the parser changes what it finds or the format of the file changes, so a store
     * written by an older Marko is dropped
     */
    private const int VERSION = 2;

    /** @var array<string, array{modifiedTime: int, size: int, classNames: list<string>}> the store file as load() read it */
    private array $stored = [];

    public function path(): string
    {
        return $this->projectPaths->resolve('storage/cache/discovery-development.json');
    }

    public function load(): void
    {
        $this->stored = $this->read();
        clearstatcache();

        foreach ($this->stored as $storedPath => $entry) {
            $path = $this->projectPath($storedPath);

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
        $files = [];

        foreach (ParsedFiles::all() as $file) {
            $files[$this->storedPath($file->path)] = [
                'modifiedTime' => $file->modifiedTime,
                'size' => $file->size,
                'classNames' => $file->classNames,
            ];
        }

        // Compared and written in the form of the file, sorted by its keys
        ksort($files);
        ksort($this->stored);

        if ($files === $this->stored) {
            return;
        }

        $this->writeData(['version' => self::VERSION, 'files' => $files]);
    }

    protected function label(): string
    {
        return 'development discovery store';
    }

    /**
     * The entries of the store file, all of them validated. A missing store, one of another version
     * and a corrupt one (which is reported) have none.
     *
     * @return array<string, array{modifiedTime: int, size: int, classNames: list<string>}>
     */
    private function read(): array
    {
        $data = $this->readData(self::VERSION);

        if ($data === null) {
            return [];
        }

        if (!is_array($data['files'] ?? null)) {
            $this->corrupt("'files' must be an object");

            return [];
        }

        foreach ($data['files'] as $path => $entry) {
            if (!$this->isValidEntry($path, $entry)) {
                $this->corrupt("the entry '$path' has the wrong shape");

                return [];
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
}
