<?php

declare(strict_types=1);

namespace Marko\Core\Module;

use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Plugin\OtherPlugins;
use Marko\Core\Support\StreamContext;
use ParseError;
use StreamException;

/**
 * Parses module configuration from composer.json and module.php files.
 *
 * composer.json provides: name, version, require (standard Composer metadata)
 * module.php provides: enabled, sequence, bindings, fallbacks, singletons, boot, globalMiddleware, discovery,
 * shutdown, arguments, plugins, disabledPlugins, enabledPlugins (Marko-specific config)
 */
class ManifestParser
{
    private const array KNOWN_KEYS = [
        'enabled',
        'sequence',
        'bindings',
        'fallbacks',
        'singletons',
        'boot',
        'globalMiddleware',
        'discovery',
        'shutdown',
        'arguments',
        'plugins',
        'disabledPlugins',
        'enabledPlugins',
    ];

    private const array PLUGIN_METHOD_KEYS = [
        'before',
        'after',
        'disabled',
        'enabled',
    ];

    /**
     * Parse a module directory containing composer.json and optionally module.php.
     *
     * @param string $modulePath Path to the module directory
     * @throws ModuleException|ArgumentException|PluginException If composer.json is missing or invalid, or arguments
     *     or plugin entries are malformed
     */
    public function parse(
        string $modulePath,
    ): ModuleManifest {
        $composerData = $this->parseComposerJson($modulePath);

        return $this->build(
            $this->parseModulePhp($modulePath),
            $composerData['name'],
            $composerData['version'] ?? '1.0.0',
            $this->extractMarkoRequirements($composerData['require'] ?? []),
            $composerData['autoload']['psr-4'] ?? [],
            $composerData['extra'] ?? [],
            $modulePath . '/module.php',
        );
    }

    /**
     * Rebuild a manifest from its cached composer data and the module's live module.php.
     *
     * Never reads composer.json. module.php is still required, so its closures
     * (bindings, boot and shutdown callbacks) stay live.
     *
     * @throws ModuleException|ArgumentException|PluginException If module.php is invalid, or its arguments or
     *     plugin entries are malformed
     */
    public function parseCached(
        CachedModule $cachedModule,
    ): ModuleManifest {
        return $this->build(
            $this->parseModulePhp($cachedModule->path),
            $cachedModule->name,
            $cachedModule->version,
            $cachedModule->require,
            $cachedModule->autoload,
            $cachedModule->extra,
            $cachedModule->path . '/module.php',
            $cachedModule->path,
            $cachedModule->source,
        );
    }

    /**
     * @param array<string, mixed> $moduleData
     * @param array<string, string> $require
     * @param array<string, string> $autoload
     * @param array<string, mixed> $extra
     * @throws ArgumentException|PluginException If the arguments or plugin entries are not shaped correctly
     */
    private function build(
        array $moduleData,
        string $name,
        string $version,
        array $require,
        array $autoload,
        array $extra,
        string $modulePhpPath,
        string $path = '',
        string $source = '',
    ): ModuleManifest {
        $sequence = $moduleData['sequence'] ?? [];

        return new ModuleManifest(
            $name,
            $version,
            $moduleData['enabled'] ?? true,
            $require,
            $sequence['after'] ?? [],
            $sequence['before'] ?? [],
            $moduleData['bindings'] ?? [],
            $moduleData['singletons'] ?? [],
            $path,
            $source,
            $autoload,
            $moduleData['boot'] ?? null,
            $moduleData['globalMiddleware'] ?? [],
            $extra,
            $moduleData['discovery'] ?? [],
            $moduleData['shutdown'] ?? null,
            $this->validatedArguments($moduleData['arguments'] ?? [], $name),
            $moduleData['fallbacks'] ?? [],
            $this->validatedPlugins($moduleData['plugins'] ?? [], $name, $modulePhpPath),
            $this->validatedSwitchList(
                $moduleData['disabledPlugins'] ?? [],
                $name,
                $modulePhpPath,
                "'disabledPlugins'",
                "'disabledPlugins' => [MyPlugin::class]",
            ),
            $this->validatedSwitchList(
                $moduleData['enabledPlugins'] ?? [],
                $name,
                $modulePhpPath,
                "'enabledPlugins'",
                "'enabledPlugins' => [MyPlugin::class]",
            ),
        );
    }

    /**
     * @return array<class-string, array<string, mixed>>
     * @throws ArgumentException If the arguments are not shaped as class => [parameter => value]
     */
    private function validatedArguments(
        mixed $arguments,
        string $module,
    ): array {
        if (!is_array($arguments)) {
            throw ArgumentException::invalidShape(
                module: $module,
                problem: 'it must be an array, ' . get_debug_type($arguments) . ' given',
            );
        }

        foreach ($arguments as $class => $parameters) {
            if (
                !is_string($class)
                || $class === ''
            ) {
                throw ArgumentException::invalidShape(
                    module: $module,
                    problem: 'each key must be a non-empty class name string',
                );
            }

            if (!is_array($parameters)) {
                throw ArgumentException::invalidShape(
                    module: $module,
                    problem: "the entry for '$class' must be an array keyed by parameter name",
                );
            }

            foreach (array_keys($parameters) as $parameter) {
                if (
                    !is_string($parameter)
                    || $parameter === ''
                ) {
                    throw ArgumentException::invalidShape(
                        module: $module,
                        problem: "every key under '$class' must be a non-empty parameter name string",
                    );
                }
            }
        }

        return $arguments;
    }

    /**
     * Check the shape of the 'plugins' key and strip leading backslashes from its class names.
     *
     * @return array<class-string, array<string, array<string, array<int, class-string>>>>
     * @throws PluginException If the entries are not shaped as class => [method => [key => [class, ...]]]
     */
    private function validatedPlugins(
        mixed $plugins,
        string $module,
        string $moduleFile,
    ): array {
        if (!is_array($plugins)) {
            throw PluginException::invalidModuleEntry(
                module: $module,
                moduleFile: $moduleFile,
                problem: "'plugins' must be an array, " . get_debug_type($plugins) . ' given',
                line: $this->pluginsLine(),
            );
        }

        $validated = [];

        foreach ($plugins as $target => $methods) {
            $targetClass = is_string($target) ? ltrim($target, '\\') : '';

            if ($targetClass === '') {
                throw PluginException::invalidModuleEntry(
                    module: $module,
                    moduleFile: $moduleFile,
                    problem: "each key of 'plugins' must be a target class name",
                    line: $this->pluginsLine(),
                );
            }

            if (isset($validated[$targetClass])) {
                throw PluginException::invalidModuleEntry(
                    module: $module,
                    moduleFile: $moduleFile,
                    problem: "'$targetClass' is a key of 'plugins' twice, with and without a leading backslash",
                    line: $this->pluginsLine("\\$targetClass::class"),
                );
            }

            $validated[$targetClass] = $this->validatedPluginMethods($methods, $module, $moduleFile, $targetClass);
        }

        return $validated;
    }

    /**
     * @return array<string, array<string, array<int, class-string>>>
     * @throws PluginException If the entry is not shaped as method => [key => [class, ...]]
     */
    private function validatedPluginMethods(
        mixed $methods,
        string $module,
        string $moduleFile,
        string $targetClass,
    ): array {
        $targetLine = $this->pluginsLine("\\$targetClass::class");

        if (!is_array($methods)) {
            throw PluginException::invalidModuleEntry(
                module: $module,
                moduleFile: $moduleFile,
                problem: "the entry for '$targetClass' must be an array keyed by method name",
                line: $targetLine,
            );
        }

        $validated = [];

        foreach ($methods as $method => $lists) {
            if (
                !is_string($method)
                || $method === ''
            ) {
                throw PluginException::invalidModuleEntry(
                    module: $module,
                    moduleFile: $moduleFile,
                    problem: "the entry for '$targetClass' must be keyed by method name",
                    line: $targetLine,
                );
            }

            if (!is_array($lists)) {
                throw PluginException::invalidModuleEntry(
                    module: $module,
                    moduleFile: $moduleFile,
                    problem: "the entry for '$targetClass::$method()' must be an array",
                    line: $this->pluginsLine("\\$targetClass::class", $method),
                );
            }

            $validated[$method] = [];

            foreach ($lists as $key => $classNames) {
                // A class list where the timing keys should be: the method level was left out
                if (
                    is_int($key)
                    && in_array($method, self::PLUGIN_METHOD_KEYS, true)
                ) {
                    throw PluginException::invalidModuleEntry(
                        module: $module,
                        moduleFile: $moduleFile,
                        problem: "'$method' is written directly under '$targetClass': the method name is missing between "
                            . "the class and '$method'",
                        line: $this->pluginsLine("\\$targetClass::class", key: $method),
                    );
                }

                if (!in_array($key, self::PLUGIN_METHOD_KEYS, true)) {
                    throw PluginException::invalidModuleEntry(
                        module: $module,
                        moduleFile: $moduleFile,
                        problem: "unknown key '$key' for '$targetClass::$method()', valid keys are: "
                            . implode(', ', self::PLUGIN_METHOD_KEYS),
                        line: $this->pluginsLine("\\$targetClass::class", $method),
                    );
                }

                $subject = "'$key' for '$targetClass::$method()'";
                $listLine = $this->pluginsLine("\\$targetClass::class", $method, $key);
                $validated[$method][$key] = in_array($key, ['before', 'after'], true)
                    ? $this->validatedClassList($classNames, $module, $moduleFile, $subject, $listLine)
                    : $this->validatedSwitchList($classNames, $module, $moduleFile, $subject, $listLine);
            }
        }

        return $validated;
    }

    /**
     * @return array<int, class-string>
     * @throws PluginException If the value is not a list of non-empty class name strings
     */
    private function validatedClassList(
        mixed $classNames,
        string $module,
        string $moduleFile,
        string $subject,
        string $line,
    ): array {
        if (
            !is_array($classNames)
            || !array_is_list($classNames)
            || !array_all($classNames, $this->isClassName(?))
        ) {
            throw PluginException::invalidModuleEntry(
                module: $module,
                moduleFile: $moduleFile,
                problem: "$subject must be a list of non-empty class name strings",
                line: $line,
            );
        }

        return array_map(ltrim(?, '\\'), $classNames);
    }

    private function isClassName(
        mixed $className,
    ): bool {
        return is_string($className)
            && ltrim($className, '\\') !== '';
    }

    /**
     * A list of plugins to turn off or on: a class list without the order marker.
     *
     * @return array<int, class-string>
     * @throws PluginException If the value is not a list of class names, or holds the OtherPlugins marker
     */
    private function validatedSwitchList(
        mixed $classNames,
        string $module,
        string $moduleFile,
        string $subject,
        string $line,
    ): array {
        $validated = $this->validatedClassList($classNames, $module, $moduleFile, $subject, $line);

        if (in_array(OtherPlugins::class, $validated, true)) {
            throw PluginException::invalidModuleEntry(
                module: $module,
                moduleFile: $moduleFile,
                problem: "$subject cannot contain OtherPlugins, the marker only belongs in 'before' and 'after'",
                line: $line,
            );
        }

        return $validated;
    }

    /**
     * The line to write in module.php, as shown in shape errors.
     */
    private function pluginsLine(
        string $target = 'TargetClass::class',
        string $method = 'method',
        string $key = 'before',
    ): string {
        $classNames = in_array($key, ['before', 'after'], true)
            ? 'MyPlugin::class, OtherPlugins::class'
            : 'MyPlugin::class';

        return "'plugins' => [$target => ['$method' => ['$key' => [$classNames]]]]";
    }

    /**
     * Parse composer.json file (required).
     *
     * @return array<string, mixed>
     * @throws ModuleException If composer.json is missing or invalid
     */
    private function parseComposerJson(
        string $modulePath,
    ): array {
        $composerPath = $modulePath . '/composer.json';

        if (!is_file($composerPath)) {
            throw ModuleException::invalidManifest(
                moduleName: basename($modulePath),
                reason: 'Missing required composer.json file',
            );
        }

        try {
            $content = file_get_contents($composerPath, context: StreamContext::throwing());
        } catch (StreamException $e) {
            throw ModuleException::invalidManifest(
                moduleName: basename($modulePath),
                reason: 'Unable to read composer.json file: ' . StreamContext::reason($e),
                previous: $e,
            );
        }

        // A read error after the file was opened returns a short string, not false.
        $reason = StreamContext::lastReason();

        if (
            $content === false
            || $reason !== null
        ) {
            throw ModuleException::invalidManifest(
                moduleName: basename($modulePath),
                reason: 'Unable to read composer.json file: ' . ($reason ?? 'it could not be read'),
            );
        }

        $data = json_decode($content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw ModuleException::invalidManifest(
                moduleName: basename($modulePath),
                reason: 'Invalid JSON in composer.json: ' . json_last_error_msg(),
            );
        }

        if (
            !isset($data['name'])
            || !is_string($data['name'])
        ) {
            throw ModuleException::invalidManifest(
                moduleName: basename($modulePath),
                reason: "Missing required 'name' field in composer.json",
            );
        }

        return $data;
    }

    /**
     * Parse module.php file (optional, provides Marko-specific config).
     *
     * @return array<string, mixed>
     * @throws ModuleException If module.php has a syntax error, returns no array, or has an unknown or missing key
     */
    private function parseModulePhp(
        string $modulePath,
    ): array {
        $modulePhpPath = $modulePath . '/module.php';

        if (!is_file($modulePhpPath)) {
            return []; // module.php is optional
        }

        try {
            $data = require $modulePhpPath;
        } catch (ParseError $e) {
            throw ModuleException::invalidManifest(
                moduleName: basename($modulePath),
                reason: "PHP syntax error in module.php: {$e->getMessage()}",
            );
        }

        if (!is_array($data)) {
            throw ModuleException::invalidManifest(
                moduleName: basename($modulePath),
                reason: 'module.php must return an array',
            );
        }

        $this->assertKnownKeys($data, $modulePhpPath);

        return $data;
    }

    /**
     * @param array<array-key, mixed> $data
     * @throws ModuleException If module.php has a key Marko does not know, or a value without a key
     */
    private function assertKnownKeys(
        array $data,
        string $modulePhpPath,
    ): void {
        foreach (array_keys($data) as $key) {
            if (is_int($key)) {
                throw ModuleException::manifestEntryWithoutKey(
                    modulePhpPath: $modulePhpPath,
                    validKeys: self::KNOWN_KEYS,
                );
            }

            if (!in_array($key, self::KNOWN_KEYS, true)) {
                throw ModuleException::unknownManifestKey(
                    modulePhpPath: $modulePhpPath,
                    key: $key,
                    validKeys: self::KNOWN_KEYS,
                );
            }
        }
    }

    /**
     * Extract only Marko module dependencies from composer require.
     *
     * Filters out non-module dependencies (php, ext-*, etc.)
     *
     * @param array<string, string> $require
     * @return array<string, string>
     */
    private function extractMarkoRequirements(
        array $require,
    ): array {
        return array_filter(
            $require,
            fn (string $package) => $package !== 'php'
                && $package !== 'php-64bit'
                && !str_starts_with($package, 'ext-')
                && !str_starts_with($package, 'lib-'),
            ARRAY_FILTER_USE_KEY,
        );
    }
}
