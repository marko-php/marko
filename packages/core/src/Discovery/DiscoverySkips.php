<?php

declare(strict_types=1);

namespace Marko\Core\Discovery;

/**
 * Process-wide record of everything discovery skipped because its module
 * suggests a package that is not installed.
 *
 * Every ClassFileParser records here, including the parsers discovery classes
 * construct internally, so tooling such as `discovery:cache` can report the full list.
 */
class DiscoverySkips
{
    /** @var array<string, DiscoverySkip> keyed by file path and class name */
    private static array $skips = [];

    /**
     * Record a skip. A class already recorded for a file keeps its first entry.
     */
    public static function record(
        DiscoverySkip $skip,
    ): void {
        self::$skips[$skip->key()] ??= $skip;
    }

    /**
     * @return list<DiscoverySkip>
     */
    public static function all(): array
    {
        return array_values(self::$skips);
    }

    public static function clear(): void
    {
        self::$skips = [];
    }
}
