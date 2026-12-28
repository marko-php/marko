<?php

declare(strict_types=1);

namespace Marko\Core\Discovery;

/**
 * Process-wide scope in which ClassFileParser walks a directory once and reads a file once,
 * whichever parser asks.
 *
 * Parsers are constructed in many places, so the scope is static. The walk and read counts are
 * of real work only, and are counted whether a scope is open or not.
 */
class DiscoveryScope
{
    private static bool $open = false;

    /** @var array<string, list<string>> PHP file paths keyed by the directory that was walked */
    private static array $listings = [];

    /**
     * @var array<string, array{modifiedTime: int, size: int, source: string}> file sources keyed by path,
     *      with the state the file was in before it was read
     */
    private static array $sources = [];

    private static int $walkCount = 0;

    private static int $readCount = 0;

    /**
     * Start a scope anew: whatever is held is dropped and the counts start at zero.
     */
    public static function open(): void
    {
        self::close();
        self::$open = true;
        self::$walkCount = 0;
        self::$readCount = 0;
    }

    /**
     * Release the listings and sources. The counts stay readable until the next open().
     */
    public static function close(): void
    {
        self::$open = false;
        self::$listings = [];
        self::$sources = [];
    }

    public static function isOpen(): bool
    {
        return self::$open;
    }

    /**
     * @return ?list<string> Null when the directory has not been remembered
     */
    public static function listing(
        string $directory,
    ): ?array {
        return self::$listings[$directory] ?? null;
    }

    /**
     * @param list<string> $paths
     */
    public static function rememberListing(
        string $directory,
        array $paths,
    ): void {
        self::$listings[$directory] = $paths;
    }

    /**
     * @return ?string Null when the source has not been remembered, or was remembered for another
     *         modified time or size
     */
    public static function source(
        string $path,
        int $modifiedTime,
        int $size,
    ): ?string {
        $entry = self::$sources[$path] ?? null;

        if (
            $entry === null
            || $entry['modifiedTime'] !== $modifiedTime
            || $entry['size'] !== $size
        ) {
            return null;
        }

        return $entry['source'];
    }

    public static function rememberSource(
        string $path,
        int $modifiedTime,
        int $size,
        string $source,
    ): void {
        self::$sources[$path] = ['modifiedTime' => $modifiedTime, 'size' => $size, 'source' => $source];
    }

    public static function readCount(): int
    {
        return self::$readCount;
    }

    public static function countRead(): void
    {
        self::$readCount++;
    }

    public static function walkCount(): int
    {
        return self::$walkCount;
    }

    public static function countWalk(): void
    {
        self::$walkCount++;
    }
}
