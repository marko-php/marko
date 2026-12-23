<?php

declare(strict_types=1);

namespace Marko\Testing;

use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Module\ModuleAutoloader;

/**
 * Registers the PSR-4 autoloaders of the modules in app/ and modules/.
 *
 * TestCase::setUp() calls this too, but a test file's file-level code and datasets run
 * before any setUp(). The Pest plugin AutoloadModulesPlugin covers those in test files.
 * Pest loads tests/Expectations.php, Helpers.php, Pest.php and Datasets/, in this order,
 * before it boots plugins. If one of them uses module classes while it loads, call
 * ModuleAutoloading::register() first: at the top of tests/Pest.php for Pest.php and
 * Datasets/, else at the top of the file itself.
 */
class ModuleAutoloading
{
    /** @var array<string, true> Roots registered in this process; a failed registration is not kept */
    private static array $registeredRoots = [];

    /**
     * Register the autoloaders once per project root and process.
     *
     * @param ?string $projectRoot Null finds it, see projectRoot()
     * @throws ModuleException|ArgumentException|PluginException
     */
    public static function register(
        ?string $projectRoot = null,
    ): void {
        $projectRoot ??= self::projectRoot();

        if (isset(self::$registeredRoots[$projectRoot])) {
            return;
        }

        new ModuleAutoloader(
            modulesPath: $projectRoot . '/modules',
            appPath: $projectRoot . '/app',
            parser: new ManifestParser(),
        )->register();

        self::$registeredRoots[$projectRoot] = true;
    }

    /**
     * Walk up from the current working directory to the first directory that has a vendor/ directory.
     */
    public static function projectRoot(): string
    {
        $dir = getcwd();

        if ($dir === false) {
            return '';
        }

        while ($dir !== dirname($dir)) {
            if (is_dir($dir . '/vendor')) {
                return $dir;
            }

            $dir = dirname($dir);
        }

        return $dir;
    }
}
