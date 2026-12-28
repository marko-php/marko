<?php

declare(strict_types=1);

namespace Marko\Core\Discovery;

use Marko\Core\Command\CommandDefinition;
use Marko\Core\Container\PreferenceRecord;
use Marko\Core\Event\ObserverDefinition;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Module\CachedModule;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Path\ProjectPaths;
use Marko\Core\Plugin\PluginArrangement;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Support\ErrorCapture;
use Marko\Core\Support\StreamContext;
use Random\RandomException;
use StreamException;

/**
 * Reads and writes the compiled discovery cache file.
 *
 * Besides the preferences, plugins, observers and commands found by attribute
 * discovery, the file holds the plugin arrangement, the resolved module list
 * (composer-derived fields, paths relative to the project root), the global
 * middleware order, one section per DiscoveryCacheContributorInterface, and a
 * fingerprint of the installed packages, module directories and root config
 * files so a stale file fails loudly.
 *
 * @phpstan-type CachePayload array{preferences: PreferenceRecord[], plugins: PluginDefinition[], observers: ObserverDefinition[], commands: CommandDefinition[], modules?: array<ModuleManifest|CachedModule>, globalMiddleware?: array<int, string>, sections?: array<string, array<mixed>>, pluginArrangement?: PluginArrangement}
 * @phpstan-type LoadedCache array{preferences: PreferenceRecord[], plugins: PluginDefinition[], observers: ObserverDefinition[], commands: CommandDefinition[], modules: CachedModule[], globalMiddleware: array<int, string>, sections: array<string, array<mixed>>, pluginArrangement: PluginArrangement}
 */
class DiscoveryCache
{
    public const int CACHE_VERSION = 8;

    private const array REQUIRED_KEYS = [
        'fingerprint',
        'modules',
        'preferences',
        'plugins',
        'observers',
        'commands',
        'globalMiddleware',
        'sections',
        'pluginArrangement',
    ];

    public function __construct(
        private readonly ProjectPaths $projectPaths,
        private readonly DiscoveryEnvironment $discoveryEnvironment,
        private readonly DiscoveryFingerprint $discoveryFingerprint = new DiscoveryFingerprint(),
    ) {}

    /**
     * Returns the absolute path to the cache file.
     *
     * Absolute paths (Unix, Windows drive or UNC) are used unchanged;
     * relative paths are resolved against the project base.
     */
    private function resolveCachePath(): string
    {
        return $this->projectPaths->resolve($this->discoveryEnvironment->cachePath());
    }

    /**
     * Returns the absolute path to the cache file (public accessor).
     */
    public function path(): string
    {
        return $this->resolveCachePath();
    }

    /**
     * Returns true if the cache file currently exists.
     */
    public function exists(): bool
    {
        return file_exists($this->resolveCachePath());
    }

    /**
     * Removes the cache file and the development stores (class names and vendor files), when they exist.
     * Idempotent — safe to call when absent.
     *
     * @throws DiscoveryCacheException When a file exists and cannot be removed
     */
    public function clear(): void
    {
        new DevelopmentClassNames($this->projectPaths)->clear();
        new DevelopmentVendorFiles($this->projectPaths)->clear();

        $path = $this->resolveCachePath();
        if (file_exists($path)) {
            try {
                unlink($path, StreamContext::throwing());
            } catch (StreamException $e) {
                // Another process may have removed it first
                clearstatcache(true, $path);

                if (file_exists($path)) {
                    throw DiscoveryCacheException::notWritable(
                        path: $path,
                        reason: StreamContext::reason($e),
                        previous: $e,
                    );
                }
            }
        }
    }

    /**
     * Serializes the discovery payload to a PHP return-array file using var_export.
     *
     * Writes atomically via a temp file in the same directory, then rename().
     * The file is made readable and writable by its owner only (0600), because
     * contributor sections can hold resolved secrets.
     *
     * The fingerprint of the current project is computed and stored with the payload.
     *
     * @param CachePayload $payload
     *
     * @throws DiscoveryCacheException|ModuleException|RandomException
     */
    public function write(
        array $payload,
    ): void {
        $path = $this->resolveCachePath();
        $dir = dirname($path);

        if (!is_dir($dir)) {
            try {
                mkdir($dir, 0755, true, StreamContext::throwing());
            } catch (StreamException $e) {
                // Another process may have created it first
                if (!is_dir($dir)) {
                    throw DiscoveryCacheException::notWritable(
                        path: $path,
                        reason: StreamContext::reason($e),
                        previous: $e,
                    );
                }
            }
        }

        $data = [
            'version' => self::CACHE_VERSION,
            'fingerprint' => $this->discoveryFingerprint->compute($this->projectPaths),
            'modules' => array_map(
                $this->exportModule(?),
                array_values($payload['modules'] ?? []),
            ),
            'globalMiddleware' => array_values($payload['globalMiddleware'] ?? []),
            'sections' => $payload['sections'] ?? [],
            'pluginArrangement' => ($payload['pluginArrangement'] ?? new PluginArrangement())->toArray(),
            'preferences' => array_map(
                fn (PreferenceRecord $r) => [
                    'replacement' => $r->replacement,
                    'replaces' => $r->replaces,
                ],
                $payload['preferences'],
            ),
            'plugins' => array_map(
                fn (PluginDefinition $d) => [
                    'pluginClass' => $d->pluginClass,
                    'targetClass' => $d->targetClass,
                    'beforeMethods' => $d->beforeMethods,
                    'afterMethods' => $d->afterMethods,
                ],
                $payload['plugins'],
            ),
            'observers' => array_map(
                fn (ObserverDefinition $d) => [
                    'observerClass' => $d->observerClass,
                    'eventClass' => $d->eventClass,
                    'priority' => $d->priority,
                    'async' => $d->async,
                ],
                $payload['observers'],
            ),
            'commands' => array_map(
                fn (CommandDefinition $d) => [
                    'commandClass' => $d->commandClass,
                    'name' => $d->name,
                    'description' => $d->description,
                    'aliases' => $d->aliases,
                    'flags' => $d->flags,
                    'destructive' => $d->destructive,
                    'options' => $d->options,
                ],
                $payload['commands'],
            ),
        ];

        $content = "<?php\n\n// This file is generated by Marko — do not edit. Run vendor/bin/marko discovery:clear to remove.\n\nreturn " . var_export(
            $data,
            true,
        ) . ";\n";

        $tmp = $this->tempPath($dir);

        $previousUmask = umask(0077);

        try {
            // A full disk raises a plain warning that no stream context stops, so ErrorCapture catches it
            $written = ErrorCapture::run($reason, fn (): int|false => $this->writeTempFile($tmp, $content));
        } catch (StreamException $e) {
            throw DiscoveryCacheException::notWritable(path: $path, reason: StreamContext::reason($e), previous: $e);
        } finally {
            umask($previousUmask);
        }

        if ($written === false) {
            throw DiscoveryCacheException::notWritable(path: $path, reason: StreamContext::lastReason() ?? $reason);
        }

        // Sections can hold resolved secrets (the config section holds database passwords and app keys)
        if (!ErrorCapture::run($reason, fn (): bool => chmod($tmp, 0600))) {
            unlink($tmp, StreamContext::silent());

            throw DiscoveryCacheException::notWritable(path: $path, reason: $reason);
        }

        try {
            rename($tmp, $path, StreamContext::throwing());
        } catch (StreamException $e) {
            unlink($tmp, StreamContext::silent());

            throw DiscoveryCacheException::notWritable(path: $path, reason: StreamContext::reason($e), previous: $e);
        }
    }

    /**
     * Loads and hydrates the cache file into typed value objects.
     *
     * The file is executable PHP, so before including it the file and its
     * directory must not be world-writable and must be owned by the user
     * running PHP (or root). Otherwise another local user could plant code.
     *
     * Checks, in order: the file returns an array, its version matches, every
     * section is well-formed, and its fingerprint matches the current project
     * (a mismatch means packages or modules changed since it was compiled).
     *
     * @return LoadedCache
     *
     * @throws DiscoveryCacheException|ModuleException
     */
    public function load(): array
    {
        $path = $this->resolveCachePath();

        if (!file_exists($path)) {
            throw DiscoveryCacheException::unreadable($path);
        }

        $this->assertTrusted($path);
        $this->assertTrusted(dirname($path));

        $data = include $path;

        if (!is_array($data)) {
            throw DiscoveryCacheException::malformed(path: $path, reason: 'cache file must return an array');
        }

        if (!array_key_exists('version', $data)) {
            throw DiscoveryCacheException::malformed(path: $path, reason: "missing required key 'version'");
        }

        if ($data['version'] !== self::CACHE_VERSION) {
            throw DiscoveryCacheException::versionMismatch(
                path: $path,
                found: (int) $data['version'],
                expected: self::CACHE_VERSION,
            );
        }

        foreach (self::REQUIRED_KEYS as $key) {
            if (!array_key_exists($key, $data)) {
                throw DiscoveryCacheException::malformed(path: $path, reason: "missing required key '$key'");
            }
        }

        $plugins = $this->hydratePlugins($path, $data['plugins']);

        $loaded = [
            'preferences' => $this->hydratePreferences($path, $data['preferences']),
            'plugins' => $plugins,
            'observers' => $this->hydrateObservers($path, $data['observers']),
            'commands' => $this->hydrateCommands($path, $data['commands']),
            'modules' => $this->hydrateModules($path, $data['modules']),
            'globalMiddleware' => $this->hydrateGlobalMiddleware($path, $data['globalMiddleware']),
            'sections' => $this->hydrateSections($path, $data['sections']),
            'pluginArrangement' => PluginArrangement::fromArray($path, $data['pluginArrangement'], $plugins),
        ];

        if ($data['fingerprint'] !== $this->discoveryFingerprint->compute($this->projectPaths)) {
            throw DiscoveryCacheException::stale(
                path: $path,
                reason: 'installed packages (vendor/composer/installed.json), the module directories under modules/ and app/, or the root config/*.php files changed since it was compiled',
            );
        }

        return $loaded;
    }

    /**
     * Returns an unguessable temp file name in the cache directory, so another
     * local user cannot pre-create it (or a symlink at it) before the write.
     *
     * @throws RandomException
     */
    protected function tempPath(
        string $dir,
    ): string {
        return $dir . '/.discovery_cache_' . bin2hex(random_bytes(8)) . '.tmp';
    }

    /**
     * Writes the temp file. `write()` calls this under a 0077 umask so the file
     * is never readable by anyone but its owner, even for an instant.
     *
     * @throws StreamException
     */
    protected function writeTempFile(
        string $tmp,
        string $content,
    ): int|false {
        return file_put_contents($tmp, $content, context: StreamContext::throwing());
    }

    /**
     * Returns the effective uid of the running process, or null where it
     * cannot be determined (Windows, or the posix extension is missing), in
     * which case the ownership check is skipped.
     */
    protected function currentUid(): ?int
    {
        if (
            PHP_OS_FAMILY === 'Windows'
            || !function_exists('posix_geteuid')
        ) {
            return null;
        }

        return posix_geteuid();
    }

    /**
     * Refuses a cache file or directory that someone other than the running
     * user could have written to.
     *
     * @throws DiscoveryCacheException
     */
    private function assertTrusted(
        string $target,
    ): void {
        clearstatcache(true, $target);
        $perms = ErrorCapture::run($reason, fn (): int|false => fileperms($target));

        if ($perms === false) {
            throw DiscoveryCacheException::untrusted(
                path: $target,
                reason: 'its permissions could not be read' . ($reason !== null ? ": $reason" : ''),
            );
        }

        if (($perms & 0002) !== 0) {
            throw DiscoveryCacheException::untrusted(path: $target, reason: 'it is world-writable');
        }

        $uid = $this->currentUid();

        if ($uid === null) {
            return;
        }

        $owner = ErrorCapture::run($reason, fn (): int|false => fileowner($target));

        if ($owner === false) {
            throw DiscoveryCacheException::untrusted(
                path: $target,
                reason: 'its owner could not be read' . ($reason !== null ? ": $reason" : ''),
            );
        }

        if (
            $owner !== $uid
            && $owner !== 0
        ) {
            throw DiscoveryCacheException::untrusted(
                path: $target,
                reason: "it is owned by uid $owner, not by uid $uid running PHP (or root)",
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function exportModule(
        ModuleManifest|CachedModule $module,
    ): array {
        $module = $module instanceof ModuleManifest ? CachedModule::fromManifest($module) : $module;
        $prefix = $this->projectPaths->base . '/';

        return [
            'name' => $module->name,
            'version' => $module->version,
            'path' => str_starts_with($module->path, $prefix) ? substr($module->path, strlen($prefix)) : $module->path,
            'source' => $module->source,
            'require' => $module->require,
            'autoload' => $module->autoload,
            'extra' => $module->extra,
            'after' => $module->after,
            'before' => $module->before,
            'globalMiddleware' => $module->globalMiddleware,
            'plugins' => $module->plugins,
            'disabledPlugins' => $module->disabledPlugins,
            'enabledPlugins' => $module->enabledPlugins,
        ];
    }

    /**
     * @return CachedModule[]
     *
     * @throws DiscoveryCacheException
     */
    private function hydrateModules(
        string $path,
        mixed $records,
    ): array {
        if (!is_array($records)) {
            throw DiscoveryCacheException::malformed(path: $path, reason: "'modules' must be an array");
        }

        $result = [];
        foreach ($records as $i => $record) {
            if (!is_array($record)) {
                throw DiscoveryCacheException::malformed(path: $path, reason: "modules[$i] must be an array");
            }
            $this->assertStringField($path, $record, 'modules', $i, 'name');
            $this->assertStringField($path, $record, 'modules', $i, 'version');
            $this->assertStringField($path, $record, 'modules', $i, 'path');
            $this->assertStringField($path, $record, 'modules', $i, 'source');
            $this->assertArrayField($path, $record, 'modules', $i, 'require');
            $this->assertArrayField($path, $record, 'modules', $i, 'autoload');
            $this->assertArrayField($path, $record, 'modules', $i, 'extra');
            $this->assertArrayField($path, $record, 'modules', $i, 'after');
            $this->assertArrayField($path, $record, 'modules', $i, 'before');
            $this->assertArrayField($path, $record, 'modules', $i, 'globalMiddleware');
            $this->assertArrayField($path, $record, 'modules', $i, 'plugins');
            $this->assertArrayField($path, $record, 'modules', $i, 'disabledPlugins');
            $this->assertArrayField($path, $record, 'modules', $i, 'enabledPlugins');

            $result[] = new CachedModule(
                $record['name'],
                $record['version'],
                $this->projectPaths->resolve($record['path']),
                $record['source'],
                $record['require'],
                $record['autoload'],
                $record['extra'],
                $record['after'],
                $record['before'],
                $record['globalMiddleware'],
                $record['plugins'],
                $record['disabledPlugins'],
                $record['enabledPlugins'],
            );
        }

        return $result;
    }

    /**
     * @return array<int, string>
     *
     * @throws DiscoveryCacheException
     */
    private function hydrateGlobalMiddleware(
        string $path,
        mixed $classes,
    ): array {
        if (!is_array($classes)) {
            throw DiscoveryCacheException::malformed(path: $path, reason: "'globalMiddleware' must be an array");
        }

        foreach ($classes as $i => $class) {
            if (!is_string($class)) {
                throw DiscoveryCacheException::malformed(path: $path, reason: "globalMiddleware[$i] must be a string");
            }
        }

        return array_values($classes);
    }

    /**
     * @return array<string, array<mixed>>
     *
     * @throws DiscoveryCacheException
     */
    private function hydrateSections(
        string $path,
        mixed $sections,
    ): array {
        if (!is_array($sections)) {
            throw DiscoveryCacheException::malformed(path: $path, reason: "'sections' must be an array");
        }

        foreach ($sections as $key => $section) {
            if (
                !is_string($key)
                || !is_array($section)
            ) {
                throw DiscoveryCacheException::malformed(path: $path, reason: "sections.$key must be an array");
            }
        }

        return $sections;
    }

    /**
     * @return PreferenceRecord[]
     * @throws DiscoveryCacheException
     */
    private function hydratePreferences(
        string $path,
        mixed $records,
    ): array {
        if (!is_array($records)) {
            throw DiscoveryCacheException::malformed(path: $path, reason: "'preferences' must be an array");
        }

        $result = [];
        foreach ($records as $i => $record) {
            if (!is_array($record)) {
                throw DiscoveryCacheException::malformed(path: $path, reason: "preferences[$i] must be an array");
            }
            $this->assertStringField($path, $record, 'preferences', $i, 'replacement');
            $this->assertStringField($path, $record, 'preferences', $i, 'replaces');

            $result[] = new PreferenceRecord(
                $record['replacement'],
                $record['replaces'],
            );
        }

        return $result;
    }

    /**
     * @return PluginDefinition[]
     * @throws DiscoveryCacheException
     */
    private function hydratePlugins(
        string $path,
        mixed $records,
    ): array {
        if (!is_array($records)) {
            throw DiscoveryCacheException::malformed(path: $path, reason: "'plugins' must be an array");
        }

        $result = [];
        foreach ($records as $i => $record) {
            if (!is_array($record)) {
                throw DiscoveryCacheException::malformed(path: $path, reason: "plugins[$i] must be an array");
            }
            $this->assertStringField($path, $record, 'plugins', $i, 'pluginClass');
            $this->assertStringField($path, $record, 'plugins', $i, 'targetClass');
            $this->assertArrayField($path, $record, 'plugins', $i, 'beforeMethods');
            $this->assertArrayField($path, $record, 'plugins', $i, 'afterMethods');

            $result[] = new PluginDefinition(
                $record['pluginClass'],
                $record['targetClass'],
                $record['beforeMethods'],
                $record['afterMethods'],
            );
        }

        return $result;
    }

    /**
     * @return ObserverDefinition[]
     * @throws DiscoveryCacheException
     */
    private function hydrateObservers(
        string $path,
        mixed $records,
    ): array {
        if (!is_array($records)) {
            throw DiscoveryCacheException::malformed(path: $path, reason: "'observers' must be an array");
        }

        $result = [];
        foreach ($records as $i => $record) {
            if (!is_array($record)) {
                throw DiscoveryCacheException::malformed(path: $path, reason: "observers[$i] must be an array");
            }
            $this->assertStringField($path, $record, 'observers', $i, 'observerClass');
            $this->assertStringField($path, $record, 'observers', $i, 'eventClass');
            $this->assertIntField($path, $record, 'observers', $i, 'priority');
            $this->assertBoolField($path, $record, 'observers', $i, 'async');

            $result[] = new ObserverDefinition(
                $record['observerClass'],
                $record['eventClass'],
                $record['priority'],
                $record['async'],
            );
        }

        return $result;
    }

    /**
     * @return CommandDefinition[]
     * @throws DiscoveryCacheException
     */
    private function hydrateCommands(
        string $path,
        mixed $records,
    ): array {
        if (!is_array($records)) {
            throw DiscoveryCacheException::malformed(path: $path, reason: "'commands' must be an array");
        }

        $result = [];
        foreach ($records as $i => $record) {
            if (!is_array($record)) {
                throw DiscoveryCacheException::malformed(path: $path, reason: "commands[$i] must be an array");
            }
            $this->assertStringField($path, $record, 'commands', $i, 'commandClass');
            $this->assertStringField($path, $record, 'commands', $i, 'name');
            $this->assertStringField($path, $record, 'commands', $i, 'description');
            $this->assertArrayField($path, $record, 'commands', $i, 'aliases');
            $this->assertArrayField($path, $record, 'commands', $i, 'flags');
            $this->assertBoolField($path, $record, 'commands', $i, 'destructive');
            $this->assertArrayField($path, $record, 'commands', $i, 'options');

            $result[] = new CommandDefinition(
                $record['commandClass'],
                $record['name'],
                $record['description'],
                $record['aliases'],
                $record['flags'],
                $record['destructive'],
                $record['options'],
            );
        }

        return $result;
    }

    /**
     * @param array<mixed> $record
     *
     * @throws DiscoveryCacheException
     */
    private function assertStringField(
        string $path,
        array $record,
        string $section,
        int|string $index,
        string $field,
    ): void {
        if (!array_key_exists($field, $record)) {
            throw DiscoveryCacheException::malformed(
                path: $path,
                reason: $section . "[$index] missing required field '$field'",
            );
        }
        if (!is_string($record[$field])) {
            throw DiscoveryCacheException::malformed(
                path: $path,
                reason: $section . "[$index].$field must be a string",
            );
        }
    }

    /**
     * @param array<mixed> $record
     *
     * @throws DiscoveryCacheException
     */
    private function assertArrayField(
        string $path,
        array $record,
        string $section,
        int|string $index,
        string $field,
    ): void {
        if (!array_key_exists($field, $record)) {
            throw DiscoveryCacheException::malformed(
                path: $path,
                reason: $section . "[$index] missing required field '$field'",
            );
        }
        if (!is_array($record[$field])) {
            throw DiscoveryCacheException::malformed(
                path: $path,
                reason: $section . "[$index].$field must be an array",
            );
        }
    }

    /**
     * @param array<mixed> $record
     *
     * @throws DiscoveryCacheException
     */
    private function assertIntField(
        string $path,
        array $record,
        string $section,
        int|string $index,
        string $field,
    ): void {
        if (!array_key_exists($field, $record)) {
            throw DiscoveryCacheException::malformed(
                path: $path,
                reason: $section . "[$index] missing required field '$field'",
            );
        }
        if (!is_int($record[$field])) {
            throw DiscoveryCacheException::malformed(path: $path, reason: $section . "[$index].$field must be an int");
        }
    }

    /**
     * @param array<mixed> $record
     *
     * @throws DiscoveryCacheException
     */
    private function assertBoolField(
        string $path,
        array $record,
        string $section,
        int|string $index,
        string $field,
    ): void {
        if (!array_key_exists($field, $record)) {
            throw DiscoveryCacheException::malformed(
                path: $path,
                reason: $section . "[$index] missing required field '$field'",
            );
        }
        if (!is_bool($record[$field])) {
            throw DiscoveryCacheException::malformed(path: $path, reason: $section . "[$index].$field must be a bool");
        }
    }
}
