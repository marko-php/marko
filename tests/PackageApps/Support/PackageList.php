<?php

declare(strict_types=1);

namespace Marko\Tests\PackageApps;

use JsonException;

/**
 * Compares the packages of the repository with the cases and exceptions of the
 * package-apps suite. The rule methods take plain lists, so they can be tested
 * without the real folders; packages(), cases() and exceptions() read them.
 *
 * Names are package names without the marko/ prefix, which is also the folder
 * name under packages/.
 */
class PackageList
{
    /**
     * @return array<string, bool> Package name => whether its composer.json has extra.marko.module: true
     * @throws JsonException
     */
    public static function packages(): array
    {
        $packages = [];

        foreach (glob(dirname(__DIR__, 3) . '/packages/*/composer.json') ?: [] as $file) {
            $composer = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            $packages[basename(dirname($file))] = ($composer['extra']['marko']['module'] ?? false) === true;
        }

        ksort($packages);

        return $packages;
    }

    /**
     * @return list<string> Names of the files in Cases/
     */
    public static function cases(): array
    {
        return self::fileNames(__DIR__ . '/../Cases');
    }

    /**
     * Loads the small exception files, one statement each.
     *
     * @return array<string, PackageException>
     */
    public static function exceptions(): array
    {
        $exceptions = [];

        foreach (self::fileNames(__DIR__ . '/../Exceptions') as $name) {
            $exceptions[$name] = require __DIR__ . "/../Exceptions/$name.php";
        }

        return $exceptions;
    }

    /**
     * @param array<string, bool> $packages
     * @param list<string> $cases
     * @param array<string, PackageException> $exceptions
     * @return list<string>
     */
    public static function missing(
        array $packages,
        array $cases,
        array $exceptions,
    ): array {
        $problems = [];

        foreach (array_keys($packages) as $package) {
            if (
                !in_array($package, $cases, true)
                && !isset($exceptions[$package])
            ) {
                $problems[] = "Package $package has no case and no exception. Add tests/PackageApps/Cases/$package.php and run it with composer test:packages.";
            }
        }

        return $problems;
    }

    /**
     * @param array<string, bool> $packages
     * @param list<string> $cases
     * @param array<string, PackageException> $exceptions
     * @return list<string>
     */
    public static function unknown(
        array $packages,
        array $cases,
        array $exceptions,
    ): array {
        $problems = [];

        foreach ($cases as $case) {
            if (!isset($packages[$case])) {
                $problems[] = "tests/PackageApps/Cases/$case.php is a case for a package that does not exist.";
            }
        }

        foreach (array_keys($exceptions) as $exception) {
            if (!isset($packages[$exception])) {
                $problems[] = "tests/PackageApps/Exceptions/$exception.php is an exception for a package that does not exist.";
            }
        }

        return $problems;
    }

    /**
     * @param list<string> $cases
     * @param array<string, PackageException> $exceptions
     * @return list<string>
     */
    public static function withBoth(
        array $cases,
        array $exceptions,
    ): array {
        $problems = [];

        foreach ($cases as $case) {
            if (isset($exceptions[$case])) {
                $problems[] = "Package $case has a case and an exception. The case works now: delete tests/PackageApps/Exceptions/$case.php.";
            }
        }

        return $problems;
    }

    /**
     * Only a package that is not a module may be a permanent exception.
     *
     * @param array<string, bool> $packages
     * @param array<string, PackageException> $exceptions
     * @return list<string>
     */
    public static function moduleExceptionsWithoutIssue(
        array $packages,
        array $exceptions,
    ): array {
        $problems = [];

        foreach ($exceptions as $package => $exception) {
            if (
                ($packages[$package] ?? false)
                && $exception->issue === null
            ) {
                $problems[] = "Package $package is a module, so its exception in tests/PackageApps/Exceptions/$package.php needs the issue that fixes it.";
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private static function fileNames(
        string $directory,
    ): array {
        $names = array_map(
            basename(?, '.php'),
            glob("$directory/*.php") ?: [],
        );

        sort($names);

        return $names;
    }
}
