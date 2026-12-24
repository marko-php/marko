<?php

declare(strict_types=1);

namespace Marko\Database\Migration;

use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Module\ModuleDiscovery;
use Marko\Core\Path\ProjectPaths;
use Marko\Database\Exceptions\MigrationException;

/**
 * Discovers data migrations across vendor, modules, and app directories.
 *
 * Data migrations are discovered in the package folders of:
 * - vendor/*\/*
 * - modules/*\/*
 * - app/*
 *
 * In each package folder two places are scanned, directly in the folder and not in subfolders:
 * - Data/*.php next to src/: every file is a data migration, in every package
 * - src/Data/*.php: only when the package's composer.json marks it as a Marko module
 *   (extra.marko.module: true). A file there that declares a named class, interface, trait or enum
 *   is an ordinary class and is skipped; it is read, never run. Every other file is a data migration.
 *
 * What a file returns is not checked here: DataMigrator runs it or throws when it is not a data migration.
 * When one module has the same file name in both places, discovery throws, because only one could be recorded.
 */
readonly class DataMigrationDiscovery
{
    private string $vendorPath;

    private string $modulesPath;

    private string $appPath;

    public function __construct(
        ProjectPaths $paths,
        private ClassFileParser $classFileParser = new ClassFileParser(),
    ) {
        $this->vendorPath = $paths->vendor;
        $this->modulesPath = $paths->modules;
        $this->appPath = $paths->app;
    }

    /**
     * Discover all data migrations from all sources.
     *
     * @return array<array{name: string, path: string, source: string}>
     * @throws MigrationException|ModuleException
     */
    public function discover(): array
    {
        $migrations = [];

        foreach ($this->packagePatterns() as $source => $pattern) {
            $migrations = [...$migrations, ...$this->discoverFromPackages($pattern, $source)];
        }

        // Sort by filename to ensure consistent order
        usort($migrations, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $migrations;
    }

    /**
     * The places discover() scans, for messages that tell where a data migration was looked for.
     *
     * @return array<string>
     */
    public function searchedLocations(): array
    {
        $locations = [];

        foreach ($this->packagePatterns() as $pattern) {
            $locations[] = "$pattern/Data";
            $locations[] = "$pattern/src/Data (Marko modules only)";
        }

        return $locations;
    }

    /**
     * The glob pattern of the package folders in each source.
     *
     * @return array<string, string>
     */
    private function packagePatterns(): array
    {
        return [
            'vendor' => $this->vendorPath . '/*/*',
            'modules' => $this->modulesPath . '/*/*',
            'app' => $this->appPath . '/*',
        ];
    }

    /**
     * Discover data migrations in every package folder matching a glob pattern.
     *
     * @return array<array{name: string, path: string, source: string}>
     * @throws MigrationException|ModuleException
     */
    private function discoverFromPackages(
        string $pattern,
        string $source,
    ): array {
        $migrations = [];

        foreach (glob($pattern, GLOB_ONLYDIR) ?: [] as $package) {
            $migrations = [...$migrations, ...$this->discoverInPackage($package, $source)];
        }

        return $migrations;
    }

    /**
     * Discover the data migrations of one package folder.
     *
     * @return array<array{name: string, path: string, source: string}>
     * @throws MigrationException|ModuleException
     */
    private function discoverInPackage(
        string $package,
        string $source,
    ): array {
        $files = glob("$package/Data/*.php") ?: [];

        if ($this->isMarkoModule($package)) {
            $files = [...$files, ...$this->dataMigrationFilesInSrc($package)];
        }

        $migrations = [];

        foreach ($files as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);

            if (isset($migrations[$name])) {
                throw MigrationException::duplicateDataMigration(
                    migrationName: $name,
                    firstPath: $migrations[$name]['path'],
                    secondPath: $file,
                );
            }

            $migrations[$name] = [
                'name' => $name,
                'path' => $file,
                'source' => $source,
            ];
        }

        return array_values($migrations);
    }

    /**
     * The files in src/Data that declare no named class, interface, trait or enum.
     *
     * @return array<string>
     * @throws ModuleException
     */
    private function dataMigrationFilesInSrc(
        string $package,
    ): array {
        return array_values(array_filter(
            glob("$package/src/Data/*.php") ?: [],
            fn (string $file): bool => $this->classFileParser->extractClassNames($file) === [],
        ));
    }

    /**
     * Whether the package folder's composer.json marks it as a Marko module.
     *
     * @throws ModuleException
     */
    private function isMarkoModule(
        string $package,
    ): bool {
        $composer = json_decode($this->classFileParser->readSource("$package/composer.json"), true);

        return is_array($composer)
            && ModuleDiscovery::declaresMarkoModule($composer);
    }
}
