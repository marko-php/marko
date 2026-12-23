<?php

declare(strict_types=1);

namespace Marko\Core\Module;

use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PluginException;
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
     * @throws ModuleException|ArgumentException|PluginException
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

                if ($this->isMarkoModule($packagePath, reportInvalidJson: false)) {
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
     * @throws ModuleException|ArgumentException|PluginException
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
     * @throws ModuleException|ArgumentException|PluginException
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
                && $this->isMarkoModule($modulePath, reportUnregistered: true)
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
     * Invalid JSON that is not to be reported means the directory is not a module.
     *
     * @throws ModuleException If composer.json cannot be read, is invalid and to be reported, or leaves a
     *                         folder with module files unregistered when that is to be reported
     */
    private function isMarkoModule(
        string $path,
        bool $reportInvalidJson = true,
        bool $reportUnregistered = false,
    ): bool {
        $composer = $this->readComposer($path, $reportInvalidJson);

        if ($composer === null) {
            return false;
        }

        if (self::declaresMarkoModule($composer)) {
            return true;
        }

        if (
            $reportUnregistered
            && !$this->declaresOptOut($composer)
            && $this->hasModuleFiles($path)
        ) {
            throw ModuleException::unregisteredAppFolder($path);
        }

        return false;
    }

    /**
     * Whether composer.json explicitly says the folder is not a module (extra.marko.module: false).
     *
     * @param array<mixed> $composer
     */
    private function declaresOptOut(
        array $composer,
    ): bool {
        $extra = $composer['extra'] ?? null;
        $marko = is_array($extra) ? ($extra['marko'] ?? null) : null;

        return is_array($marko)
            && ($marko['module'] ?? null) === false;
    }

    /**
     * Whether the directory holds a module.php or a src directory, as a module would.
     *
     * A folder with a package.json and no composer.json or module.php is a
     * JavaScript project, whose src directory says nothing about Marko.
     */
    private function hasModuleFiles(
        string $path,
    ): bool {
        if (is_file($path . '/module.php')) {
            return true;
        }

        return is_dir($path . '/src')
            && (
                is_file($path . '/composer.json')
                || !is_file($path . '/package.json')
            );
    }

    /**
     * Read and decode a directory's composer.json once.
     *
     * Returns an empty array when there is no composer.json, and null when the
     * directory is to be skipped: the file was removed while reading, or holds
     * invalid JSON that is not to be reported.
     *
     * @return array<mixed>|null
     * @throws ModuleException If composer.json cannot be read, or is invalid and to be reported
     */
    private function readComposer(
        string $path,
        bool $reportInvalidJson,
    ): ?array {
        $composerPath = $path . '/composer.json';

        if (!is_file($composerPath)) {
            return [];
        }

        try {
            $contents = file_get_contents($composerPath, context: StreamContext::throwing());
        } catch (StreamException $e) {
            clearstatcache(true, $composerPath);

            // A deploy can remove composer.json after the directory was listed.
            if (!is_file($composerPath)) {
                return null;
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

        $problem = match (true) {
            json_last_error() !== JSON_ERROR_NONE => json_last_error_msg(),
            (
                !is_array($data)
                || !str_starts_with(ltrim($contents), '{')
            ) => 'the file must hold a JSON object',
            default => null,
        };

        if ($problem === null) {
            return $data;
        }

        if ($reportInvalidJson) {
            throw ModuleException::invalidComposerJson($composerPath, $problem);
        }

        return null;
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
            fallbacks: $manifest->fallbacks,
            plugins: $manifest->plugins,
            disabledPlugins: $manifest->disabledPlugins,
            enabledPlugins: $manifest->enabledPlugins,
        );
    }

    /**
     * @param array<ModuleManifest> $modules
     * @throws ModuleException|ArgumentException|PluginException
     */
    private function discoverRecursively(
        string $dir,
        string $source,
        array &$modules,
        bool $inDependencyFolder = false,
    ): void {
        if ($this->isMarkoModule($dir, reportInvalidJson: !$inDependencyFolder)) {
            $manifest = $this->parser->parse($dir);
            $modules[] = $this->withPathAndSource($manifest, $dir, $source);

            return; // Don't recurse into module directories
        }

        // No module found, recurse into subdirectories
        $items = $this->scanDirectory($dir);

        foreach ($items as $item) {
            $itemPath = $dir . '/' . $item;

            if (is_dir($itemPath)) {
                $this->discoverRecursively(
                    $itemPath,
                    $source,
                    $modules,
                    $inDependencyFolder
                        || $item === 'vendor'
                        || $item === 'node_modules',
                );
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
