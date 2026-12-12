<?php

declare(strict_types=1);

namespace Marko\CodeIndexer\Module;

use Closure;
use Marko\CodeIndexer\ValueObject\ModuleInfo;
use Marko\Core\Module\ModuleDiscovery;
use Marko\Core\Path\ProjectPaths;
use Marko\Core\Support\StreamContext;
use StreamException;

class ModuleWalker
{
    private readonly string $rootPath;

    public function __construct(
        ProjectPaths $paths,
    ) {
        $this->rootPath = $paths->base;
    }

    /** @return list<ModuleInfo> */
    public function walk(): array
    {
        /** @var array<string, ModuleInfo> $byName key = composer name */
        $byName = [];

        foreach ($this->collectVendor() as $info) {
            $byName[$info->name] = $info;
        }

        foreach ($this->collectModules() as $info) {
            $byName[$info->name] = $info;
        }

        foreach ($this->collectApp() as $info) {
            $byName[$info->name] = $info;
        }

        return array_values($byName);
    }

    /**
     * Only Marko modules (composer.json extra.marko.module: true, the same rule
     * core's ModuleDiscovery boots by, applied to vendor/, modules/ and app/
     * alike) are indexed. Other Composer
     * packages hold no attributes, config or translations Marko reads, and some
     * ship huge generated PHP files that are too costly to parse.
     *
     * @return list<ModuleInfo>
     */
    private function collectVendor(): array
    {
        $results = [];
        $pattern = $this->rootPath . '/vendor/*/*/composer.json';

        foreach (glob($pattern) ?: [] as $composerFile) {
            $info = $this->buildModuleInfo($composerFile, 'vendor');
            if ($info !== null) {
                $results[] = $info;
            }
        }

        return $results;
    }

    /**
     * Mirrors core's ModuleDiscovery::discoverInModules(): a directory that is
     * a flagged Marko module (extra.marko.module: true) is taken and never
     * descended into, so a module's
     * own vendor/ stays unindexed. Any other directory, including one holding
     * an unflagged composer.json, is recursed through.
     *
     * @return list<ModuleInfo>
     */
    private function collectModules(): array
    {
        $modulesDir = $this->rootPath . '/modules';

        if (!is_dir($modulesDir)) {
            return [];
        }

        return $this->discoverRecursively($modulesDir);
    }

    /**
     * One level only (app/*), flagged modules only, like core's discoverInApp().
     *
     * @return list<ModuleInfo>
     */
    private function collectApp(): array
    {
        $results = [];
        $pattern = $this->rootPath . '/app/*/composer.json';

        foreach (glob($pattern) ?: [] as $composerFile) {
            $info = $this->buildModuleInfo($composerFile, 'app');
            if ($info !== null) {
                $results[] = $info;
            }
        }

        return $results;
    }

    /** @return list<ModuleInfo> */
    private function discoverRecursively(
        string $dir,
    ): array {
        $info = $this->buildModuleInfo($dir . '/composer.json', 'modules');

        if ($info !== null) {
            return [$info];
        }

        $results = [];

        foreach ($this->listDirectory($dir) as $item) {
            if (
                $item === '.'
                || $item === '..'
            ) {
                continue;
            }

            $itemPath = $dir . '/' . $item;

            if (is_dir($itemPath)) {
                array_push($results, ...$this->discoverRecursively($itemPath));
            }
        }

        return $results;
    }

    /** @return list<string> */
    private function listDirectory(
        string $dir,
    ): array {
        try {
            $items = scandir($dir, context: StreamContext::throwing());
        } catch (StreamException) {
            // The index is best effort: a directory that cannot be listed is skipped.
            return [];
        }

        return $items === false ? [] : $items;
    }

    /**
     * Returns null, without loading module.php, unless composer.json names a
     * package that declares the Marko module flag. Core boots nothing else, so
     * a manifest it would not load is never executed here either.
     */
    private function buildModuleInfo(
        string $composerFile,
        string $source,
    ): ?ModuleInfo {
        if (!is_file($composerFile)) {
            return null;
        }

        $contents = file_get_contents($composerFile, context: StreamContext::silent());
        if ($contents === false) {
            return null;
        }

        $data = json_decode($contents, true);
        if (
            !is_array($data)
            || !isset($data['name'])
            || !is_string($data['name'])
        ) {
            return null;
        }

        if (!ModuleDiscovery::declaresMarkoModule($data)) {
            return null;
        }

        $name = $data['name'];
        $path = dirname($composerFile);
        $namespace = $this->extractNamespace($data);
        $manifest = $this->loadManifest($path);

        return new ModuleInfo(
            name: $name,
            path: $path,
            namespace: $namespace,
            manifest: $manifest,
            source: $source,
            templatesFor: $this->extractTemplatesFor($data),
            require: $this->extractRequire($data),
        );
    }

    /** @param array<string, mixed> $composerData */
    private function extractTemplatesFor(
        array $composerData,
    ): ?string {
        $templatesFor = $composerData['extra']['marko']['templates_for'] ?? null;

        return is_string($templatesFor) ? $templatesFor : null;
    }

    /**
     * @param array<string, mixed> $composerData
     * @return array<string, string>
     */
    private function extractRequire(
        array $composerData,
    ): array {
        $require = $composerData['require'] ?? [];

        if (!is_array($require)) {
            return [];
        }

        return array_filter(
            $require,
            fn (mixed $constraint, int|string $package): bool => is_string($package)
                && is_string($constraint),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /** @param array<string, mixed> $composerData */
    private function extractNamespace(
        array $composerData,
    ): string {
        $psr4 = $composerData['autoload']['psr-4'] ?? [];
        if (
            is_array($psr4)
            && count($psr4) > 0
        ) {
            return (string) array_key_first($psr4);
        }

        return '';
    }

    /** @return array<string, mixed> */
    private function loadManifest(
        string $path,
    ): array {
        $manifestFile = $path . '/module.php';
        if (!file_exists($manifestFile)) {
            return [];
        }

        $manifest = require $manifestFile;

        return is_array($manifest) ? self::stripClosures($manifest) : [];
    }

    /**
     * Replace closures with a sentinel so the manifest is serializable for caching.
     *
     * @param array<int|string, mixed> $value
     * @return array<int|string, mixed>
     */
    private static function stripClosures(
        array $value,
    ): array {
        foreach ($value as $k => $v) {
            if ($v instanceof Closure) {
                $value[$k] = '<closure>';
            } elseif (is_array($v)) {
                $value[$k] = self::stripClosures($v);
            }
        }

        return $value;
    }
}
