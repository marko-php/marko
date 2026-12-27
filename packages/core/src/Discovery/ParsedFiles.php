<?php

declare(strict_types=1);

namespace Marko\Core\Discovery;

/**
 * Process-wide record of the PHP files that were tokenized.
 *
 * Parsers are constructed in many places, so the record is static: every
 * ClassFileParser asks it before it tokenizes a file.
 */
class ParsedFiles
{
    /** @var array<string, ParsedFile> keyed by path */
    private static array $files = [];

    private static int $parseCount = 0;

    /**
     * The entry of a file, or null when there is none or when the file is gone or has another
     * modified time or size than the entry, so a process that outlives its boot sees the change.
     */
    public static function find(
        string $path,
    ): ?ParsedFile {
        $file = self::$files[$path] ?? null;

        clearstatcache(true, $path);

        if (
            $file === null
            || !is_file($path)
            || filemtime($path) !== $file->modifiedTime
            || filesize($path) !== $file->size
        ) {
            return null;
        }

        return $file;
    }

    /**
     * Remember a tokenization and count it.
     */
    public static function record(
        ParsedFile $file,
    ): void {
        self::$files[$file->path] = $file;
        self::$parseCount++;
    }

    /**
     * Remember an entry that no tokenization of this process produced, so none is counted.
     */
    public static function seed(
        ParsedFile $file,
    ): void {
        self::$files[$file->path] = $file;
    }

    /**
     * @return array<string, ParsedFile> keyed by path
     */
    public static function all(): array
    {
        return self::$files;
    }

    public static function parseCount(): int
    {
        return self::$parseCount;
    }

    public static function clear(): void
    {
        self::$files = [];
        self::$parseCount = 0;
    }
}
