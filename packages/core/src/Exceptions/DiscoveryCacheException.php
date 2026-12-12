<?php

declare(strict_types=1);

namespace Marko\Core\Exceptions;

use Marko\Core\Discovery\DiscoveryCacheContributorInterface;
use Throwable;

class DiscoveryCacheException extends MarkoException
{
    public static function invalidEnabledValue(
        string $value,
    ): self {
        return new self(
            message: 'Environment variable "DISCOVERY_CACHE_ENABLED" must be a boolean',
            context: sprintf('Got "%s" while deciding whether boot may use the discovery cache', $value),
            suggestion: 'Set DISCOVERY_CACHE_ENABLED to one of: true, false, 1, 0, yes, no, on, off (case-insensitive). Leave it empty to disable the cache, or remove it to enable the cache.',
        );
    }

    public static function unreadable(
        string $path,
    ): self {
        return new self(
            message: "Discovery cache file '$path' could not be read",
            context: "While loading the discovery cache from '$path'",
            suggestion: "Delete '$path' to force re-discovery, or run vendor/bin/marko discovery:clear",
        );
    }

    public static function untrusted(
        string $path,
        string $reason,
    ): self {
        return new self(
            message: "Refusing to load the discovery cache: '$path' is not trusted because $reason",
            context: 'While checking the discovery cache before including it as PHP code',
            suggestion: "Keep the discovery cache in a directory only the application user can write to (the default storage/cache/), never a shared one such as /tmp. Fix the ownership and permissions of '$path' (e.g. chmod o-w), or delete it and run `marko discovery:cache` as the user that runs the application",
        );
    }

    public static function malformed(
        string $path,
        string $reason,
    ): self {
        return new self(
            message: "Discovery cache file '$path' is malformed: $reason",
            context: "While loading the discovery cache from '$path'",
            suggestion: "Delete '$path' to force re-discovery, or run vendor/bin/marko discovery:clear",
        );
    }

    public static function versionMismatch(
        string $path,
        int $found,
        int $expected,
    ): self {
        return new self(
            message: "Discovery cache version mismatch in '$path': found $found, expected $expected",
            context: "While loading the discovery cache from '$path'",
            suggestion: "Delete '$path' to force re-discovery, or run vendor/bin/marko discovery:clear",
        );
    }

    public static function stale(
        string $path,
        string $reason,
    ): self {
        return new self(
            message: "Discovery cache file '$path' is stale: $reason",
            context: "While loading the discovery cache from '$path'",
            suggestion: 'Run `marko discovery:cache` after every deploy (it is a required deploy step), or `marko discovery:clear` to fall back to live discovery',
        );
    }

    public static function missingSection(
        string $path,
        string $key,
    ): self {
        return new self(
            message: "Discovery cache file '$path' has no '$key' section",
            context: "While reading the '$key' section of the discovery cache",
            suggestion: 'Run `marko discovery:cache` to recompile the cache with every installed contributor',
        );
    }

    public static function malformedSection(
        string $key,
        string $reason,
    ): self {
        return new self(
            message: "Discovery cache section '$key' is malformed: $reason",
            context: "While hydrating the '$key' section of the discovery cache",
            suggestion: 'Run `marko discovery:cache` to recompile the cache, or `marko discovery:clear` to fall back to live discovery',
        );
    }

    public static function invalidContributor(
        string $moduleName,
        string $className,
        string $reason,
    ): self {
        return new self(
            message: "Module '$moduleName' declares an invalid discovery contributor '$className': $reason",
            context: "While compiling the discovery cache contributors declared in the 'discovery' key of $moduleName's module.php",
            suggestion: 'List only existing classes that implement ' . DiscoveryCacheContributorInterface::class,
        );
    }

    public static function duplicateContributorKey(
        string $key,
        string $firstClass,
        string $secondClass,
    ): self {
        return new self(
            message: "Discovery contributors '$firstClass' and '$secondClass' both use the section key '$key'",
            context: 'While compiling the discovery cache',
            suggestion: 'Give each discovery contributor a unique key()',
        );
    }

    public static function unexportableSection(
        string $key,
        string $className,
        string $reason,
    ): self {
        return new self(
            message: "Discovery contributor '$className' returned data for '$key' that cannot be cached: $reason",
            context: 'While compiling the discovery cache',
            suggestion: 'Return only scalars, null and arrays from compile() and rebuild objects when hydrating the section',
        );
    }

    public static function notWritable(
        string $path,
        ?string $reason = null,
        ?Throwable $previous = null,
    ): self {
        $context = "While writing the discovery cache to '$path'";

        if ($reason !== null) {
            $context .= ": $reason";
        }

        return new self(
            message: "Discovery cache file '$path' could not be written",
            context: $context,
            suggestion: "Ensure the directory containing '$path' is writable by the web server or CLI user",
            previous: $previous,
        );
    }
}
