<?php

declare(strict_types=1);

namespace Marko\Core\Discovery;

use Marko\Core\Path\ProjectPaths;

/**
 * Keeps the lists of VendorAttributeFiles between development boots, in a JSON file (never
 * included as PHP) that holds while vendor/composer/installed.json does not change.
 *
 * load() fills the record and save() writes it back. Call both on one instance: save() compares
 * against what load() read. Neither throws; a store that cannot be used is reported with error_log().
 * clear() removes the store, and throws when it cannot.
 */
class DevelopmentVendorFiles extends AbstractDevelopmentStore
{
    /**
     * Raise when the rule that builds a list changes or the format of the file changes, so a store
     * written by an older Marko is dropped
     */
    private const int VERSION = 2;

    /** @var array{hash: string, modifiedTime: int}|null installed.json as load() saw it */
    private ?array $installed = null;

    /** @var array{version: int, installed: mixed, directories: array<string, list<string>>}|null the store as load() accepted it */
    private ?array $stored = null;

    public function path(): string
    {
        return $this->projectPaths->resolve('storage/cache/discovery-development-vendor.json');
    }

    public function load(): void
    {
        VendorAttributeFiles::clear();
        $this->stored = null;
        $installedPath = $this->projectPaths->vendor . '/composer/installed.json';
        clearstatcache(true, $installedPath);

        // Without it there is nothing to key a list on, so everything is scanned live
        if (!is_file($installedPath)) {
            return;
        }

        $this->installed = [
            'hash' => (string) hash_file('xxh128', $installedPath),
            'modifiedTime' => (int) filemtime($installedPath),
        ];
        VendorAttributeFiles::enable($this->projectPaths->vendor);

        $data = $this->read();

        if (
            $data === null
            || $data['installed'] !== $this->installed
        ) {
            return;
        }

        ksort($data['directories']);
        $this->stored = $data;

        foreach ($data['directories'] as $directory => $files) {
            VendorAttributeFiles::record($this->projectPath($directory), array_map($this->projectPath(?), $files));
        }
    }

    public function save(): void
    {
        if (!VendorAttributeFiles::isEnabled()) {
            return;
        }

        $directories = [];

        foreach (VendorAttributeFiles::all() as $directory => $files) {
            $directories[$this->storedPath($directory)] = array_map($this->storedPath(?), $files);
        }

        // Compared and written in the form of the file, sorted by its keys
        ksort($directories);
        $data = ['version' => self::VERSION, 'installed' => $this->installed, 'directories' => $directories];

        // Unchanged since load(), or there is neither a list nor a store to replace
        if (
            $data === $this->stored
            || (
                $directories === []
                && !file_exists($this->path())
            )
        ) {
            return;
        }

        $this->writeData($data);
    }

    protected function label(): string
    {
        return 'development vendor file store';
    }

    /**
     * The store file, with every entry validated and its paths as written. A missing store, one of
     * another version or written on Windows, and a corrupt one (which is reported) give null.
     *
     * @return array{version: int, installed: mixed, directories: array<string, list<string>>}|null
     */
    private function read(): ?array
    {
        $data = $this->readData(self::VERSION);

        if ($data === null) {
            return null;
        }

        if (!is_array($data['directories'] ?? null)) {
            return $this->corrupt("'directories' must be an object");
        }

        foreach ($data['directories'] as $directory => $files) {
            if (!$this->isValidEntry($directory, $files)) {
                return $this->corrupt("the entry '$directory' has the wrong shape");
            }
        }

        if (
            DIRECTORY_SEPARATOR === '/'
            && $this->hasWindowsSeparators($data['directories'])
        ) {
            return null;
        }

        return [
            'version' => $data['version'],
            'installed' => $data['installed'] ?? null,
            'directories' => $data['directories'],
        ];
    }

    /**
     * Whether a relative file has a "\": the store was written on Windows, and where the separator
     * is "/" every such file would be skipped as missing.
     *
     * @param array<string, list<string>> $directories
     */
    private function hasWindowsSeparators(
        array $directories,
    ): bool {
        return array_any(
            $directories,
            fn (array $files): bool => array_any(
                $files,
                fn (string $file): bool => !ProjectPaths::isAbsolute($file)
                    && str_contains($file, '\\'),
            ),
        );
    }

    /**
     * The files are loaded with require_once, so each one must be a .php file inside its directory,
     * and relative or absolute like it. Checked on the paths as the store holds them.
     */
    private function isValidEntry(
        int|string $directory,
        mixed $files,
    ): bool {
        return is_string($directory)
            && is_array($files)
            && array_is_list($files)
            && array_all(
                $files,
                fn (mixed $file): bool => is_string($file)
                    // Either separator: on Windows the walk appends files with "\"
                    && (
                        str_starts_with($file, $directory . '/')
                        || str_starts_with($file, $directory . '\\')
                    )
                    && str_ends_with($file, '.php')
                    && !in_array('..', explode('/', str_replace('\\', '/', $file)), true)
                    // The directory "" passes the prefix rule for an absolute file
                    && ProjectPaths::isAbsolute($file) === ProjectPaths::isAbsolute($directory),
            );
    }
}
