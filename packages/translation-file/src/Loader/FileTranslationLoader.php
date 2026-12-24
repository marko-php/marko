<?php

declare(strict_types=1);

namespace Marko\Translation\File\Loader;

use Marko\Translation\Contracts\TranslationLoaderInterface;
use Marko\Translation\Exceptions\TranslationException;

class FileTranslationLoader implements TranslationLoaderInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $cache = [];

    /**
     * @param array<string, string> $modulePaths Module name => module path
     * @param array<string, int> $moduleTiers Module name => source tier (vendor 0, modules 1, app 2); a missing module is tier 0
     */
    public function __construct(
        private readonly string $basePath,
        private readonly array $modulePaths = [],
        private readonly array $moduleTiers = [],
        private readonly NamespaceRegistry $namespaceRegistry = new NamespaceRegistry(),
    ) {}

    /**
     * @throws TranslationException
     */
    public function load(
        string $locale,
        string $group,
        ?string $namespace = null,
    ): array {
        $cacheKey = $namespace !== null ? "$namespace::$locale.$group" : "$locale.$group";

        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $translations = [];

        foreach (array_reverse($this->resolveFileTiers($locale, $group, $namespace)) as $files) {
            $translations = array_replace_recursive(
                $this->mergeTier($files, $translations, $locale, $group, $namespace),
                $translations,
            );
        }

        $this->cache[$cacheKey] = $translations;

        return $translations;
    }

    /**
     * Register a namespace with its language directory path.
     */
    public function addNamespace(
        string $namespace,
        string $path,
    ): void {
        $this->namespaceRegistry->add($namespace, $path);
    }

    /**
     * Merge the files of one source tier, refusing two files that set the same key
     * differently unless a higher tier sets it too.
     *
     * @param list<string> $files
     * @param array<string, mixed> $settled What the higher tiers have set
     * @return array<string, mixed>
     *
     * @throws TranslationException
     */
    private function mergeTier(
        array $files,
        array $settled,
        string $locale,
        string $group,
        ?string $namespace,
    ): array {
        $merged = [];
        $loaded = [];

        foreach ($files as $file) {
            $translations = $this->readFile($file);

            foreach ($loaded as $earlierFile => $earlier) {
                $key = $this->findConflict($earlier, $translations, $settled);

                if ($key !== null) {
                    $prefix = $namespace !== null ? "$namespace::$group" : $group;

                    throw TranslationException::conflictingKey(
                        key: "$prefix.$key",
                        locale: $locale,
                        firstFile: $earlierFile,
                        secondFile: $file,
                    );
                }
            }

            $loaded[$file] = $translations;
            $merged = array_replace_recursive($merged, $translations);
        }

        return $merged;
    }

    /**
     * The dotted path of the first key the two arrays set differently, or null.
     *
     * @param array<string|int, mixed> $first
     * @param array<string|int, mixed> $second
     * @param array<string|int, mixed> $settled
     */
    private function findConflict(
        array $first,
        array $second,
        array $settled,
    ): ?string {
        foreach (array_intersect_key($second, $first) as $key => $value) {
            if (
                array_key_exists($key, $settled)
                && (
                    !is_array($settled[$key])
                    || (
                        !is_array($value)
                        && !is_array($first[$key])
                    )
                )
            ) {
                continue;
            }

            if (
                is_array($value)
                && is_array($first[$key])
            ) {
                $higher = $settled[$key] ?? [];
                $inner = $this->findConflict($first[$key], $value, $higher);

                if ($inner !== null) {
                    return "$key.$inner";
                }

                continue;
            }

            if ($value !== $first[$key]) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function readFile(
        string $path,
    ): array {
        if (!file_exists($path)) {
            return [];
        }

        $translations = require $path;

        return is_array($translations) ? $translations : [];
    }

    /**
     * @return list<list<string>> Files grouped by source tier, lowest priority first
     *
     * @throws TranslationException
     */
    private function resolveFileTiers(
        string $locale,
        string $group,
        ?string $namespace,
    ): array {
        $this->assertValidPathSegment($locale, 'locale');
        $this->assertValidPathSegment($group, 'group');

        if ($namespace === null) {
            return [
                ...$this->moduleFiles(array_keys($this->modulePaths), $locale, $group),
                [$this->basePath . '/lang/' . $locale . '/' . $group . '.php'],
            ];
        }

        $this->assertValidPathSegment($namespace, 'namespace');

        $registered = $this->namespaceRegistry->find($namespace);

        if ($registered !== null) {
            return [[$registered . '/' . $locale . '/' . $group . '.php']];
        }

        $modules = array_filter(
            array_keys($this->modulePaths),
            fn (string $module): bool => $this->shortName($module) === $namespace,
        );

        if ($modules === []) {
            throw TranslationException::namespaceNotRegistered(namespace: $namespace, locale: $locale, group: $group);
        }

        return $this->moduleFiles($modules, $locale, $group);
    }

    /**
     * @param array<string> $modules
     * @return list<list<string>> Files grouped by source tier, lowest first
     */
    private function moduleFiles(
        array $modules,
        string $locale,
        string $group,
    ): array {
        $tiers = [];

        foreach ($modules as $module) {
            $tiers[$this->moduleTiers[$module] ?? 0][] = $this->modulePaths[$module] . "/lang/$locale/$group.php";
        }

        ksort($tiers);

        return array_values($tiers);
    }

    private function shortName(
        string $module,
    ): string {
        return array_last(explode('/', $module));
    }

    /**
     * Assert that a path segment contains only safe characters.
     *
     * @throws TranslationException
     */
    private function assertValidPathSegment(
        string $value,
        string $segment,
    ): void {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
            throw TranslationException::invalidPathSegment(segment: $segment, value: $value);
        }
    }
}
