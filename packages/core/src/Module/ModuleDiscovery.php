<?php

declare(strict_types=1);

namespace Marko\Core\Module;

use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Support\StreamContext;
use StreamException;

/**
 * Discovers Marko modules in configured directories.
 *
 * A directory is a Marko module if it contains:
 * - composer.json with extra.marko.module: true (required - marks as Marko module)
 * - module.php (optional - provides Marko-specific config like bindings)
 *
 * Discovery depths vary by source:
 * - vendor: Two levels deep (vendor/vendor-name/package-name/)
 * - modules: Recursive at any depth
 * - app: One level deep (app/module-name/)
 */
readonly class ModuleDiscovery
{
    public function __construct(
        private ManifestParser $parser,
    ) {}

    /**
     * Discover modules in vendor directory (two levels deep: vendor/vendor-name/package-name/)
     *
     * @return array<ModuleManifest>
     * @throws ModuleException|ArgumentException
     */
    public function discoverInVendor(
        string $vendorDir,
    ): array {
        $modules = [];

        if (!is_dir($vendorDir)) {
            return $modules;
        }

        // Scan vendor/*/
        $vendorNames = $this->scanDirectory($vendorDir);

        foreach ($vendorNames as $vendorName) {
            $vendorPath = $vendorDir . '/' . $vendorName;

            if (!is_dir($vendorPath)) {
                continue;
            }

            // Scan vendor/vendor-name/*/
            $packageNames = $this->scanDirectory($vendorPath);

            foreach ($packageNames as $packageName) {
                $packagePath = $vendorPath . '/' . $packageName;

                if ($this->isMarkoModule($packagePath)) {
                    $manifest = $this->parser->parse($packagePath);
                    $modules[] = $this->withPathAndSource($manifest, $packagePath, 'vendor');
                }
            }
        }

        return $modules;
    }

    /**
     * Discover modules in modules directory (recursive, any depth)
     *
     * @return array<ModuleManifest>
     * @throws ModuleException|ArgumentException
     */
    public function discoverInModules(
        string $modulesDir,
    ): array {
        $modules = [];

        if (!is_dir($modulesDir)) {
            return $modules;
        }

        $this->discoverRecursively($modulesDir, 'modules', $modules);

        return $modules;
    }

    /**
     * Discover modules in app directory (one level deep: app/module-name/)
     *
     * @return array<ModuleManifest>
     * @throws ModuleException|ArgumentException
     */
    public function discoverInApp(
        string $appDir,
    ): array {
        $modules = [];

        if (!is_dir($appDir)) {
            return $modules;
        }

        // Scan app/*/
        $moduleNames = $this->scanDirectory($appDir);

        foreach ($moduleNames as $moduleName) {
            $modulePath = $appDir . '/' . $moduleName;

            if (
                is_dir($modulePath)
                && $this->isMarkoModule($modulePath)
            ) {
                $manifest = $this->parser->parse($modulePath);
                $modules[] = $this->withPathAndSource($manifest, $modulePath, 'app');
            }
        }

        return $modules;
    }

    /**
     * Check if a directory is a Marko module.
     *
     * A package is a Marko module if and only if its composer.json contains
     * extra.marko.module: true. This follows the Laravel/Symfony pattern
     * for package auto-discovery.
     *
     * @throws ModuleException If composer.json exists but cannot be read
     */
    private function isMarkoModule(
        string $path,
    ): bool {
        $composerPath = $path . '/composer.json';

        if (!is_file($composerPath)) {
            return false;
        }

        try {
            $contents = file_get_contents($composerPath, context: StreamContext::throwing());
        } catch (StreamException $e) {
            clearstatcache(true, $composerPath);

            // A deploy can remove composer.json after the directory was listed.
            if (!is_file($composerPath)) {
                return false;
            }

            throw ModuleException::unreadablePath($composerPath, StreamContext::reason($e), $e);
        }

        // A read error after the file was opened returns a short string, not false.
        $reason = StreamContext::lastReason();

        if (
            $contents === false
            || $reason !== null
        ) {
            throw ModuleException::unreadablePath($composerPath, $reason ?? 'it could not be read');
        }

        $data = json_decode($contents, true);

        if (!is_array($data)) {
            return false;
        }

        return self::declaresMarkoModule($data);
    }

    /**
     * Check whether decoded composer.json data marks its package as a Marko module.
     *
     * The single source of the rule: tools that read composer.json themselves
     * (such as the code indexer) call this instead of repeating it.
     *
     * @param array<mixed> $composerData
     */
    public static function declaresMarkoModule(
        array $composerData,
    ): bool {
        return isset($composerData['extra']['marko']['module'])
            && $composerData['extra']['marko']['module'] === true;
    }

    /**
     * Create a new manifest with path and source set.
     */
    private function withPathAndSource(
        ModuleManifest $manifest,
        string $path,
        string $source,
    ): ModuleManifest {
        return new ModuleManifest(
            name: $manifest->name,
            version: $manifest->version,
            enabled: $manifest->enabled,
            require: $manifest->require,
            after: $manifest->after,
            before: $manifest->before,
            bindings: $manifest->bindings,
            singletons: $manifest->singletons,
            path: $path,
            source: $source,
            autoload: $manifest->autoload,
            boot: $manifest->boot,
            globalMiddleware: $manifest->globalMiddleware,
            extra: $manifest->extra,
            discovery: $manifest->discovery,
            shutdown: $manifest->shutdown,
            arguments: $manifest->arguments,
        );
    }

    /**
     * @param array<ModuleManifest> $modules
     * @throws ModuleException|ArgumentException
     */
    private function discoverRecursively(
        string $dir,
        string $source,
        array &$modules,
    ): void {
        if ($this->isMarkoModule($dir)) {
            $manifest = $this->parser->parse($dir);
            $modules[] = $this->withPathAndSource($manifest, $dir, $source);

            return; // Don't recurse into module directories
        }

        // No module found, recurse into subdirectories
        $items = $this->scanDirectory($dir);

        foreach ($items as $item) {
            $itemPath = $dir . '/' . $item;

            if (is_dir($itemPath)) {
                $this->discoverRecursively($itemPath, $source, $modules);
            }
        }
    }

    /**
     * @return array<string>
     * @throws ModuleException If the directory exists but cannot be listed
     */
    private function scanDirectory(
        string $dir,
    ): array {
        try {
            $items = scandir($dir, context: StreamContext::throwing());
        } catch (StreamException $e) {
            clearstatcache(true, $dir);

            // A deploy can remove the directory after it was listed.
            if (!is_dir($dir)) {
                return [];
            }

            throw ModuleException::unreadablePath($dir, StreamContext::reason($e), $e);
        }

        if ($items === false) {
            throw ModuleException::unreadablePath($dir, StreamContext::lastReason() ?? 'it could not be read');
        }

        return array_filter($items, fn (string $item) => $item !== '.'
            && $item !== '..');
    }
}
