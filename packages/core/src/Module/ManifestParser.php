<?php

declare(strict_types=1);

namespace Marko\Core\Module;

use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Support\StreamContext;
use ParseError;
use StreamException;

/**
 * Parses module configuration from composer.json and module.php files.
 *
 * composer.json provides: name, version, require (standard Composer metadata)
 * module.php provides: enabled, sequence, bindings, fallbacks, singletons, boot, globalMiddleware, discovery,
 * shutdown, arguments (Marko-specific config)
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
    ];

    /**
     * Parse a module directory containing composer.json and optionally module.php.
     *
     * @param string $modulePath Path to the module directory
     * @throws ModuleException|ArgumentException If composer.json is missing or invalid, or arguments are malformed
     */
    public function parse(
        string $modulePath,
    ): ModuleManifest {
        $composerData = $this->parseComposerJson($modulePath);

        return $this->build(
            moduleData: $this->parseModulePhp($modulePath),
            name: $composerData['name'],
            version: $composerData['version'] ?? '1.0.0',
            require: $this->extractMarkoRequirements($composerData['require'] ?? []),
            autoload: $composerData['autoload']['psr-4'] ?? [],
            extra: $composerData['extra'] ?? [],
        );
    }

    /**
     * Rebuild a manifest from its cached composer data and the module's live module.php.
     *
     * Never reads composer.json. module.php is still required, so its closures
     * (bindings, boot and shutdown callbacks) stay live.
     *
     * @throws ModuleException|ArgumentException If module.php is invalid or its arguments are malformed
     */
    public function parseCached(
        CachedModule $cachedModule,
    ): ModuleManifest {
        return $this->build(
            moduleData: $this->parseModulePhp($cachedModule->path),
            name: $cachedModule->name,
            version: $cachedModule->version,
            require: $cachedModule->require,
            autoload: $cachedModule->autoload,
            extra: $cachedModule->extra,
            path: $cachedModule->path,
            source: $cachedModule->source,
        );
    }

    /**
     * @param array<string, mixed> $moduleData
     * @param array<string, string> $require
     * @param array<string, string> $autoload
     * @param array<string, mixed> $extra
     * @throws ArgumentException If the arguments are not shaped as class => [parameter => value]
     */
    private function build(
        array $moduleData,
        string $name,
        string $version,
        array $require,
        array $autoload,
        array $extra,
        string $path = '',
        string $source = '',
    ): ModuleManifest {
        $sequence = $moduleData['sequence'] ?? [];

        return new ModuleManifest(
            name: $name,
            version: $version,
            enabled: $moduleData['enabled'] ?? true,
            require: $require,
            after: $sequence['after'] ?? [],
            before: $sequence['before'] ?? [],
            bindings: $moduleData['bindings'] ?? [],
            singletons: $moduleData['singletons'] ?? [],
            path: $path,
            source: $source,
            autoload: $autoload,
            boot: $moduleData['boot'] ?? null,
            globalMiddleware: $moduleData['globalMiddleware'] ?? [],
            extra: $extra,
            discovery: $moduleData['discovery'] ?? [],
            shutdown: $moduleData['shutdown'] ?? null,
            arguments: $this->validatedArguments($moduleData['arguments'] ?? [], $name),
            fallbacks: $moduleData['fallbacks'] ?? [],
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
                $module,
                'it must be an array, ' . get_debug_type($arguments) . ' given',
            );
        }

        foreach ($arguments as $class => $parameters) {
            if (
                !is_string($class)
                || $class === ''
            ) {
                throw ArgumentException::invalidShape($module, 'each key must be a non-empty class name string');
            }

            if (!is_array($parameters)) {
                throw ArgumentException::invalidShape(
                    $module,
                    "the entry for '$class' must be an array keyed by parameter name",
                );
            }

            foreach (array_keys($parameters) as $parameter) {
                if (
                    !is_string($parameter)
                    || $parameter === ''
                ) {
                    throw ArgumentException::invalidShape(
                        $module,
                        "every key under '$class' must be a non-empty parameter name string",
                    );
                }
            }
        }

        return $arguments;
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
                basename($modulePath),
                'Missing required composer.json file',
            );
        }

        try {
            $content = file_get_contents($composerPath, context: StreamContext::throwing());
        } catch (StreamException $e) {
            throw ModuleException::invalidManifest(
                basename($modulePath),
                'Unable to read composer.json file: ' . StreamContext::reason($e),
                $e,
            );
        }

        // A read error after the file was opened returns a short string, not false.
        $reason = StreamContext::lastReason();

        if (
            $content === false
            || $reason !== null
        ) {
            throw ModuleException::invalidManifest(
                basename($modulePath),
                'Unable to read composer.json file: ' . ($reason ?? 'it could not be read'),
            );
        }

        $data = json_decode($content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw ModuleException::invalidManifest(
                basename($modulePath),
                'Invalid JSON in composer.json: ' . json_last_error_msg(),
            );
        }

        if (
            !isset($data['name'])
            || !is_string($data['name'])
        ) {
            throw ModuleException::invalidManifest(
                basename($modulePath),
                "Missing required 'name' field in composer.json",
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
                basename($modulePath),
                "PHP syntax error in module.php: {$e->getMessage()}",
            );
        }

        if (!is_array($data)) {
            throw ModuleException::invalidManifest(
                basename($modulePath),
                'module.php must return an array',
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
                throw ModuleException::manifestEntryWithoutKey($modulePhpPath, self::KNOWN_KEYS);
            }

            if (!in_array($key, self::KNOWN_KEYS, true)) {
                throw ModuleException::unknownManifestKey($modulePhpPath, $key, self::KNOWN_KEYS);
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
