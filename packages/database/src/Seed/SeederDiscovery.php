<?php

declare(strict_types=1);

namespace Marko\Database\Seed;

use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Exceptions\ModuleException;
use ReflectionClass;

/**
 * Discovers seeder classes in Seed and src/Seed directories.
 */
readonly class SeederDiscovery implements SeederDiscoveryInterface
{
    public function __construct(
        private ClassFileParser $classFileParser,
    ) {}

    /**
     * Discover seeders in vendor/vendor-name/package-name/Seed and src/Seed directories.
     *
     * @return array<SeederDefinition>
     * @throws ModuleException
     */
    public function discoverInVendor(
        string $vendorPath,
    ): array {
        if (!is_dir($vendorPath)) {
            return [];
        }

        $seeders = [];

        foreach ($this->findSeedDirectories($vendorPath . '/*/*') as $seedDir) {
            $seeders = array_merge($seeders, $this->discoverInPath($seedDir));
        }

        return $seeders;
    }

    /**
     * Discover seeders in modules/vendor-name/module-name/Seed and src/Seed directories.
     *
     * @return array<SeederDefinition>
     * @throws ModuleException
     */
    public function discoverInModules(
        string $modulesPath,
    ): array {
        if (!is_dir($modulesPath)) {
            return [];
        }

        $seeders = [];

        foreach ($this->findSeedDirectories($modulesPath . '/*/*') as $seedDir) {
            $seeders = array_merge($seeders, $this->discoverInPath($seedDir));
        }

        return $seeders;
    }

    /**
     * Discover seeders in app/module-name/Seed and src/Seed directories.
     *
     * @return array<SeederDefinition>
     * @throws ModuleException
     */
    public function discoverInApp(
        string $appPath,
    ): array {
        if (!is_dir($appPath)) {
            return [];
        }

        $seeders = [];

        foreach ($this->findSeedDirectories($appPath . '/*') as $seedDir) {
            $seeders = array_merge($seeders, $this->discoverInPath($seedDir));
        }

        return $seeders;
    }

    /**
     * Find the Seed and src/Seed directories of every module matching a glob pattern.
     *
     * Modules keep the order of a glob on the Seed folders, and within one module
     * Seed comes before src/Seed. The sort compares the module path with its trailing
     * slash, so "a-b" lists before "a" as a glob of the Seed folders does, and usort() is
     * stable, which keeps Seed before src/Seed.
     *
     * @return array<string>
     */
    private function findSeedDirectories(
        string $modulePattern,
    ): array {
        /** @var list<string> $seedDirs */
        $seedDirs = array_merge(
            glob($modulePattern . '/Seed', GLOB_ONLYDIR),
            glob($modulePattern . '/src/Seed', GLOB_ONLYDIR),
        );

        usort(
            $seedDirs,
            fn (string $a, string $b): int => strcmp($this->modulePath($a), $this->modulePath($b)),
        );

        return $seedDirs;
    }

    private function modulePath(
        string $seedDir,
    ): string {
        return preg_replace('#(/src)?/Seed$#', '/', $seedDir);
    }

    /**
     * Discover seeders in a specific path.
     *
     * @return array<SeederDefinition>
     * @throws ModuleException
     */
    public function discoverInPath(
        string $path,
    ): array {
        if (!is_dir($path)) {
            return [];
        }

        $seeders = [];

        foreach ($this->classFileParser->findPhpFiles($path) as $file) {
            $filePath = $file->getPathname();
            $className = $this->classFileParser->extractClassName($filePath);

            if ($className === null) {
                continue;
            }

            if (!$this->classFileParser->loadClass($filePath, $className)) {
                continue;
            }

            $reflection = new ReflectionClass($className);
            $attributes = $reflection->getAttributes(Seeder::class);

            if (count($attributes) === 0) {
                continue;
            }

            $attribute = $attributes[0]->newInstance();
            $seeders[] = new SeederDefinition(
                seederClass: $className,
                name: $attribute->name,
                order: $attribute->order,
            );
        }

        return $seeders;
    }
}
