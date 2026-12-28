<?php

declare(strict_types=1);

namespace Marko\Core\Discovery;

/**
 * Process-wide record of the directories that belong to a Composer-installed vendor package,
 * with the file list of each.
 *
 * Parsers are constructed in many places, so the record is static.
 */
class VendorAttributeFiles
{
    private static ?string $vendorPath = null;

    /** @var array<string, list<string>> file paths keyed by directory */
    private static array $lists = [];

    public static function enable(
        string $vendorPath,
    ): void {
        self::$vendorPath = $vendorPath;
    }

    public static function isEnabled(): bool
    {
        return self::$vendorPath !== null;
    }

    /**
     * Whether a directory belongs to a package Composer installed into vendor/: it lies there as
     * given, so a link into vendor/ is not covered, and its real path does too, so a symlinked
     * package is not covered either.
     */
    public static function covers(
        string $directory,
    ): bool {
        if (
            self::$vendorPath === null
            || !str_starts_with($directory, self::$vendorPath . '/')
        ) {
            return false;
        }

        $realDirectory = realpath($directory);
        $realVendorPath = realpath(self::$vendorPath);

        return $realDirectory !== false
            && $realVendorPath !== false
            && str_starts_with($realDirectory, $realVendorPath . '/');
    }

    /**
     * @return ?list<string> Null when the directory has no list
     */
    public static function find(
        string $directory,
    ): ?array {
        return self::$lists[$directory] ?? null;
    }

    /**
     * Remember the list of a directory, whether it was built or read from a store. The order is
     * kept: it decides the order in which observers and routes are registered.
     *
     * @param list<string> $files
     */
    public static function record(
        string $directory,
        array $files,
    ): void {
        self::$lists[$directory] = $files;
    }

    /**
     * @return array<string, list<string>> File paths keyed by directory
     */
    public static function all(): array
    {
        return self::$lists;
    }

    /**
     * Drop every list and disable the record.
     */
    public static function clear(): void
    {
        self::$lists = [];
        self::$vendorPath = null;
    }
}
