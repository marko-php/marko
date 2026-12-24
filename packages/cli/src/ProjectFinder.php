<?php

declare(strict_types=1);

namespace Marko\Cli;

use Marko\Cli\Exceptions\UntrustedProjectException;

class ProjectFinder
{
    /**
     * @throws UntrustedProjectException
     */
    public function find(
        ?string $startPath = null,
    ): ?string {
        $path = $startPath ?? getcwd();

        if ($path === false) {
            return null;
        }

        $path = realpath($path);

        if ($path === false) {
            return null;
        }

        while (true) {
            if (is_dir($path . '/vendor/marko/core')) {
                $this->assertTrusted($path);

                return $path;
            }

            $parent = dirname($path);

            if ($parent === $path) {
                return null;
            }

            $path = $parent;
        }
    }

    /**
     * @throws UntrustedProjectException
     */
    private function assertTrusted(
        string $root,
    ): void {
        $currentUid = $this->currentUid();

        if (
            $currentUid === null
            || in_array($root . '/vendor/autoload.php', $this->loadedFiles(), true)
            || $this->isListedSafe($root)
        ) {
            return;
        }

        $autoloader = realpath($root . '/vendor/autoload.php');
        $composerDirectory = $root . '/vendor/composer';
        $unwritable = array_filter([$root, $root . '/vendor', $autoloader]);
        $owned = array_filter([
            ...$unwritable,
            file_exists($composerDirectory) ? $composerDirectory : false,
        ]);

        foreach ($owned as $path) {
            $owner = $this->ownerOf($path);

            if (
                $owner !== $currentUid
                && $owner !== 0
            ) {
                throw UntrustedProjectException::foreignOwner(path: $path, owner: $owner, currentUid: $currentUid);
            }
        }

        foreach ($unwritable as $path) {
            $permissions = $this->permissionsOf($path);

            if (
                $permissions === false
                || ($permissions & 0002) !== 0
            ) {
                throw UntrustedProjectException::worldWritable(path: $path, currentUid: $currentUid);
            }
        }
    }

    private function isListedSafe(
        string $root,
    ): bool {
        $safe = $this->safeDirectories();

        if ($safe === false) {
            return false;
        }

        return array_any(
            explode(PATH_SEPARATOR, $safe),
            fn (string $entry): bool => $entry === '*'
                || (
                    $entry !== ''
                    && realpath($entry) === $root
                ),
        );
    }

    protected function safeDirectories(): string|false
    {
        return getenv('MARKO_SAFE_DIRECTORIES');
    }

    /**
     * @return array<int, string>
     */
    protected function loadedFiles(): array
    {
        return get_included_files();
    }

    protected function currentUid(): ?int
    {
        if (
            PHP_OS_FAMILY === 'Windows'
            || !function_exists('posix_geteuid')
        ) {
            return null;
        }

        return posix_geteuid();
    }

    protected function ownerOf(
        string $path,
    ): int|false {
        return $this->withoutWarnings(fn (): int|false => fileowner($path));
    }

    private function permissionsOf(
        string $path,
    ): int|false {
        return $this->withoutWarnings(fn (): int|false => fileperms($path));
    }

    /**
     * Runs a filesystem call and turns its warning into a plain `false` result (never `@`).
     *
     * @param callable(): (int|false) $call
     */
    private function withoutWarnings(
        callable $call,
    ): int|false {
        set_error_handler(static fn (): bool => true);

        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}
