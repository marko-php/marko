<?php

declare(strict_types=1);

namespace Marko\Core\Plugin;

use Closure;
use Marko\Core\Exceptions\DiscoveryCacheException;

/**
 * Every plugin in its resolved order: the definitions to register, and the full chain of every
 * target method, including the plugins that are off.
 */
readonly class PluginArrangement
{
    /**
     * @var array<class-string, array<string, array<string, array<class-string, int>>>>
     */
    private array $positions;

    /**
     * @param array<PluginDefinition> $definitions The active definitions, ready to register
     * @param array<class-string, array<string, array<string, list<PluginChainEntry>>>> $chains Keyed by
     *        registered target class, method and timing, in run order
     * @param array<class-string, array<string, array<string, string>>> $orderSetBy The module whose list
     *        orders a target method and timing, keyed by canonical target; no key without a list
     * @param array<class-string, array<string, array<string, list<array{module: string, plugins: array<int,
     *        class-string>}>>>> $replacedLists The lists a higher one replaced, entries as written, keyed by
     *        canonical target. Only for display
     * @param array<class-string, array<string, array<string, list<class-string>>>> $classLists The list of a
     *        class for a method and timing, with the OtherPlugins marker
     */
    public function __construct(
        public array $definitions = [],
        public array $chains = [],
        public array $orderSetBy = [],
        public array $replacedLists = [],
        public array $classLists = [],
    ) {
        $this->positions = array_map(
            fn (array $methods): array => array_map(
                fn (array $timings): array => array_map(
                    $this->runOrder(?),
                    $timings,
                ),
                $methods,
            ),
            $chains,
        );
    }

    /**
     * The arrangement as plain arrays, without the definitions: those are stored as their own section of the
     * discovery cache.
     *
     * @return array<string, array<mixed>>
     */
    public function toArray(): array
    {
        return [
            'chains' => array_map(
                fn (array $methods): array => array_map(
                    fn (array $timings): array => array_map(
                        fn (array $chain): array => array_map(get_object_vars(?), $chain),
                        $timings,
                    ),
                    $methods,
                ),
                $this->chains,
            ),
            'orderSetBy' => $this->orderSetBy,
            'replacedLists' => $this->replacedLists,
            'classLists' => $this->classLists,
        ];
    }

    /**
     * @param string $path The cache file the data is from, for error messages
     * @param array<PluginDefinition> $definitions The active definitions
     * @throws DiscoveryCacheException When the data does not have the shape toArray() gives
     */
    public static function fromArray(
        string $path,
        mixed $data,
        array $definitions,
    ): self {
        $section = fn (string $key, Closure $leaf): array => self::keyedByMethod(
            $path,
            $key,
            is_array($data) ? $data[$key] ?? null : null,
            $leaf,
        );

        return new self(
            $definitions,
            $section('chains', fn (mixed $chain, string $at): array => self::chainFrom($chain, $at, $path)),
            $section('orderSetBy', fn (mixed $module, string $at): string => self::moduleFrom($module, $at, $path)),
            $section(
                'replacedLists',
                fn (mixed $lists, string $at): array => self::replacedListsFrom($lists, $at, $path),
            ),
            $section('classLists', fn (mixed $list, string $at): array => self::classListFrom($list, $at, $path)),
        );
    }

    /**
     * One section of the data: values keyed by target class, method and timing.
     *
     * @param Closure(mixed, string): mixed $leaf Checks and builds one value, given where it is
     * @return array<string, array<string, array<string, mixed>>>
     * @throws DiscoveryCacheException
     */
    private static function keyedByMethod(
        string $path,
        string $key,
        mixed $data,
        Closure $leaf,
    ): array {
        $arrayAt = fn (mixed $value, string $at): array => is_array($value)
            ? $value
            : throw DiscoveryCacheException::malformed(path: $path, reason: "$at must be an array");
        $result = [];

        foreach ($arrayAt($data, "pluginArrangement['$key']") as $targetClass => $methods) {
            $at = "pluginArrangement['$key']['$targetClass']";

            foreach ($arrayAt($methods, $at) as $method => $timings) {
                $ofMethod = $at . "['$method']";

                foreach ($arrayAt($timings, $ofMethod) as $timing => $value) {
                    $result[$targetClass][$method][$timing] = $leaf($value, $ofMethod . "['$timing']");
                }
            }
        }

        return $result;
    }

    /**
     * @return list<PluginChainEntry>
     * @throws DiscoveryCacheException
     */
    private static function chainFrom(
        mixed $chain,
        string $at,
        string $path,
    ): array {
        if (!is_array($chain)) {
            throw DiscoveryCacheException::malformed(path: $path, reason: "$at must be an array");
        }

        $entries = [];

        foreach ($chain as $entry) {
            if (
                !is_array($entry)
                || array_keys($entry) !== ['pluginClass', 'module', 'enabled', 'placedBy', 'switchedBy']
                || !is_string($entry['pluginClass'])
                || !is_string($entry['module'])
                || !is_bool($entry['enabled'])
                || !(
                    is_string($entry['placedBy'])
                    || $entry['placedBy'] === null
                )
                || !(
                    is_string($entry['switchedBy'])
                    || $entry['switchedBy'] === null
                )
            ) {
                throw DiscoveryCacheException::malformed(
                    path: $path,
                    reason: "$at has an entry that is not a chain entry",
                );
            }

            $entries[] = new PluginChainEntry(...$entry);
        }

        return $entries;
    }

    /**
     * @throws DiscoveryCacheException
     */
    private static function moduleFrom(
        mixed $module,
        string $at,
        string $path,
    ): string {
        return is_string($module)
            ? $module
            : throw DiscoveryCacheException::malformed(path: $path, reason: "$at must be a module name");
    }

    /**
     * @return list<array{module: string, plugins: array<int, class-string>}>
     * @throws DiscoveryCacheException
     */
    private static function replacedListsFrom(
        mixed $lists,
        string $at,
        string $path,
    ): array {
        $isList = fn (mixed $list): bool => is_array($list)
            && is_string($list['module'] ?? null)
            && is_array($list['plugins'] ?? null)
            && array_all($list['plugins'], is_string(?));

        if (
            !is_array($lists)
            || !array_all($lists, fn (mixed $list): bool => $isList($list))
        ) {
            throw DiscoveryCacheException::malformed(
                path: $path,
                reason: "$at must hold lists with a module and plugins",
            );
        }

        return array_values($lists);
    }

    /**
     * @return list<class-string>
     * @throws DiscoveryCacheException
     */
    private static function classListFrom(
        mixed $list,
        string $at,
        string $path,
    ): array {
        if (
            !is_array($list)
            || !array_all($list, is_string(?))
        ) {
            throw DiscoveryCacheException::malformed(path: $path, reason: "$at must be a list of plugin classes");
        }

        return array_values($list);
    }

    /**
     * The plugins of an object in the order a list on one of its classes sets; without one, as given.
     *
     * @template T of array{pluginClass: class-string}
     * @param list<T> $plugins In the default order
     * @param list<class-string> $targetClasses The plugged targets of the object
     * @return list<T>
     */
    public function inClassOrder(
        array $plugins,
        array $targetClasses,
        string $method,
        string $timing,
    ): array {
        $list = $this->classListFor($targetClasses, $method, $timing);

        if ($list === null) {
            return $plugins;
        }

        $places = array_flip($list);
        // The sort is stable, so the plugins at the marker keep the default order
        usort(
            $plugins,
            fn (array $a, array $b): int => ($places[$a['pluginClass']] ?? $places[OtherPlugins::class])
                <=> ($places[$b['pluginClass']] ?? $places[OtherPlugins::class]),
        );

        return $plugins;
    }

    /**
     * The list of the last class that has one: the real class comes after the bound one. PHP compares method
     * names without case.
     *
     * @param list<class-string> $targetClasses
     * @return ?list<class-string>
     */
    private function classListFor(
        array $targetClasses,
        string $method,
        string $timing,
    ): ?array {
        foreach (array_reverse($targetClasses) as $targetClass) {
            $listed = array_change_key_case($this->classLists[$targetClass] ?? []);
            $list = $listed[strtolower($method)][$timing] ?? null;

            if ($list !== null) {
                return $list;
            }
        }

        return null;
    }

    /**
     * Where each plugin that is on runs for a target method and timing: the lower, the earlier.
     *
     * @return array<class-string, int> Empty when no plugin runs there
     */
    public function positions(
        string $targetClass,
        string $method,
        string $timing,
    ): array {
        return $this->positions[$targetClass][$method][$timing] ?? [];
    }

    /**
     * @param list<PluginChainEntry> $chain
     * @return array<class-string, int>
     */
    private function runOrder(
        array $chain,
    ): array {
        $enabled = array_filter($chain, fn (PluginChainEntry $entry): bool => $entry->enabled);

        return array_flip(array_column($enabled, 'pluginClass'));
    }
}
