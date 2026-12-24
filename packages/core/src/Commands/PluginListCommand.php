<?php

declare(strict_types=1);

namespace Marko\Core\Commands;

use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Core\Plugin\OtherPlugins;
use Marko\Core\Plugin\PluginArrangement;
use Marko\Core\Plugin\PluginChainEntry;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginTargetOrder;
use ReflectionException;
use ReflectionMethod;

/** @noinspection PhpUnused */
#[Command(name: 'plugin:list', description: 'Show the plugins on each method, in run order')]
readonly class PluginListCommand implements CommandInterface
{
    public function __construct(
        private PluginArrangement $pluginArrangement,
        private PreferenceRegistry $preferenceRegistry,
    ) {}

    /**
     * @throws PreferenceConflictException|ReflectionException
     */
    public function execute(
        Input $input,
        Output $output,
    ): int {
        // `Class` or `Class::method`; empty for everything
        [$class, $onlyMethod] = [...explode('::', $input->getArgument(0) ?? '', 2), ''];
        $chains = $this->pluginArrangement->chains;
        $replacedLists = $this->pluginArrangement->replacedLists;
        // Only for the keys: a list may be replaced where no plugin acts, so there is no chain
        $targets = array_replace_recursive($this->pluginArrangement->classLists, $replacedLists, $chains);
        $named = ltrim($class, '\\');

        // A class asked for by name is shown also when only its interfaces have plugins
        if (class_exists($named)) {
            $targets[$this->preferenceRegistry->getPreference($named) ?? $named] ??= [];
        }

        ksort($targets);
        $separator = '';

        foreach ($targets as $targetClass => $methods) {
            $methods = $this->methodsOfObject($targetClass, $methods);
            ksort($methods);

            // A replaced target is shown under its replacement, whose chain holds the plugins of both
            if ($this->preferenceRegistry->getPreference($targetClass) !== null) {
                continue;
            }

            if (
                $class !== ''
                && !$this->isTarget($targetClass, $class, array_keys($targets))
            ) {
                continue;
            }

            foreach ($methods as $method => $timings) {
                if (
                    $onlyMethod !== ''
                    && $method !== $onlyMethod
                ) {
                    continue;
                }

                $output->write($separator);
                $output->writeLine("$targetClass::$method()");
                $separator = "\n";

                foreach (['before', 'after'] as $timing) {
                    if (isset($timings[$timing])) {
                        $orderSetBy = $this->ofMethod(
                            $this->pluginArrangement->orderSetBy,
                            $targetClass,
                            $method,
                            $timing,
                        );
                        $output->writeLine(
                            $orderSetBy === null ? "  $timing" : "  $timing (order set by $orderSetBy)",
                        );
                        $this->writeChain($this->chainOfObject($targetClass, $method, $timing), $output);
                        $this->writeReplacedLists(
                            $this->ofMethod($replacedLists, $targetClass, $method, $timing) ?? [],
                            $output,
                        );
                    }
                }
            }
        }

        if ($separator === '') {
            $filter = $input->getArgument(0);
            $output->writeLine($filter === null ? 'No plugins registered' : "No plugins match '$filter'");
        }

        return 0;
    }

    /**
     * Whether the name stands for the target: its own name or the name of a class it replaced.
     *
     * @param list<string> $chained Every class the arrangement has something for, replaced ones included
     * @throws PreferenceConflictException
     */
    private function isTarget(
        string $targetClass,
        string $name,
        array $chained,
    ): bool {
        // The registry keeps one original per replacement, so also ask which classes lead to the target
        $names = [
            $targetClass,
            ...$this->preferenceRegistry->replacedClasses($targetClass),
            ...array_filter(
                $chained,
                fn (string $class): bool => $this->preferenceRegistry->getPreference($class) === $targetClass,
            ),
        ];

        return $this->preferenceRegistry->getPreference(ltrim($name, '\\')) === $targetClass
            || array_any($names, $this->isNamed(?, $name));
    }

    /**
     * Whether the name is the full or the short name of the class. Short names work without quoting
     * backslashes in a shell.
     */
    private function isNamed(
        string $class,
        string $name,
    ): bool {
        $name = ltrim($name, '\\');

        return $name === $class
            || $name === array_last(explode('\\', $class));
    }

    /**
     * The methods of the target and of its interfaces, each once. PHP compares method names without case, so
     * a method is named as the class spells it.
     *
     * @param array<string, array<string, mixed>> $methods The target's own, keyed by method and timing
     * @return array<string, array<string, mixed>>
     * @throws ReflectionException
     */
    private function methodsOfObject(
        string $targetClass,
        array $methods,
    ): array {
        $interfaces = $this->interfacesOf($targetClass);
        $merged = [];

        foreach ([$targetClass, ...$interfaces] as $target) {
            $ofTarget = $target === $targetClass ? $methods : $this->pluginArrangement->chains[$target] ?? [];

            foreach ($ofTarget as $method => $timings) {
                // An interface target has no interfaces to merge with, and a list may name a class that is gone
                $name = method_exists($targetClass, $method)
                    ? new ReflectionMethod($targetClass, $method)->getName()
                    : $method;
                $merged[$name] = [...$merged[$name] ?? [], ...$timings];
            }
        }

        return $merged;
    }

    /**
     * What an arrangement section has for a method and timing of a target, whatever case the method is in.
     *
     * @template TValue
     * @param array<string, array<string, array<string, TValue>>> $section
     * @return TValue|null
     */
    private function ofMethod(
        array $section,
        string $targetClass,
        string $method,
        string $timing,
    ): mixed {
        return array_change_key_case($section[$targetClass] ?? [])[strtolower($method)][$timing] ?? null;
    }

    /**
     * The chains of a class and its interfaces as one, in the order the plugins run on an object of the class.
     *
     * @param 'before'|'after' $timing
     * @return list<array{pluginClass: class-string, entry: PluginChainEntry, from: ?class-string}> from is the
     *         interface the plugin is registered under
     */
    private function chainOfObject(
        string $targetClass,
        string $method,
        string $timing,
    ): array {
        $rows = [];

        foreach ($this->targetsInOrder($targetClass, $method, $timing) as $target) {
            foreach ($this->ofMethod($this->pluginArrangement->chains, $target, $method, $timing) ?? [] as $entry) {
                $rows[$entry->pluginClass] ??= [
                    'pluginClass' => $entry->pluginClass,
                    'entry' => $entry,
                    'from' => $target === $targetClass ? null : $target,
                ];
            }
        }

        $rows = $this->pluginArrangement->inClassOrder(array_values($rows), [$targetClass], $method, $timing);
        $list = $this->ofMethod($this->pluginArrangement->classLists, $targetClass, $method, $timing);

        if ($list === null) {
            return $rows;
        }

        $module = $this->ofMethod($this->pluginArrangement->orderSetBy, $targetClass, $method, $timing);

        // The list of the class places the plugins here, not the list of the target they come from
        return array_map(
            fn (array $row): array => [
                ...$row,
                'entry' => $this->placedBy($row['entry'], in_array($row['pluginClass'], $list, true) ? $module : null),
            ],
            $rows,
        );
    }

    /**
     * The class and those of its interfaces that have a chain. The targets with a plugin that is on are ordered
     * as the registry orders them. An interface whose plugins are all off comes after the other interfaces, or
     * before the first interface that extends it, so it changes nothing about that order.
     *
     * @param 'before'|'after' $timing
     * @return list<class-string>
     */
    private function targetsInOrder(
        string $targetClass,
        string $method,
        string $timing,
    ): array {
        // Classes keep the order they are given in, so their position does not matter
        $firstPositions = [$targetClass => PHP_INT_MAX];
        $off = [];

        foreach ($this->interfacesOf($targetClass) as $interface) {
            if ($this->ofMethod($this->pluginArrangement->chains, $interface, $method, $timing) === null) {
                continue;
            }

            $position = $this->firstPosition($interface, $method, $timing);

            if ($position === null) {
                $off[$interface] = PHP_INT_MAX;
            } else {
                $firstPositions[$interface] = $position;
            }
        }

        $targets = PluginTargetOrder::order($firstPositions);

        // Parents first, so that each one finds its place before the interfaces that extend it
        foreach (PluginTargetOrder::order($off) as $interface) {
            $child = array_find_key($targets, fn (string $target): bool => is_subclass_of($target, $interface));
            array_splice($targets, $child ?? count($targets) - 1, 0, [$interface]);
        }

        return $targets;
    }

    private function placedBy(
        PluginChainEntry $entry,
        ?string $module,
    ): PluginChainEntry {
        return new PluginChainEntry(
            pluginClass: $entry->pluginClass,
            module: $entry->module,
            enabled: $entry->enabled,
            placedBy: $module,
            switchedBy: $entry->switchedBy,
        );
    }

    /**
     * @return list<class-string> Empty for an interface, which shows its own plugins only
     */
    private function interfacesOf(
        string $targetClass,
    ): array {
        return class_exists($targetClass) ? array_values(class_implements($targetClass)) : [];
    }

    /**
     * Where the first registered plugin of a target that hooks the method stands, as the registry orders
     * targets by it.
     *
     * @param 'before'|'after' $timing
     */
    private function firstPosition(
        string $targetClass,
        string $method,
        string $timing,
    ): ?int {
        $hooks = $timing === 'before' ? 'beforeMethods' : 'afterMethods';

        return array_find_key(
            $this->pluginArrangement->definitions,
            fn (PluginDefinition $plugin): bool => $plugin->targetClass === $targetClass
                && isset(array_change_key_case($plugin->$hooks)[strtolower($method)]),
        );
    }

    /**
     * @param list<array{pluginClass: class-string, entry: PluginChainEntry, from: ?class-string}> $rows Empty
     *        when no plugin acts there
     */
    private function writeChain(
        array $rows,
        Output $output,
    ): void {
        if ($rows === []) {
            return;
        }

        $classWidth = max(array_map(fn (array $row): int => strlen($row['pluginClass']), $rows));
        $moduleWidth = max(array_map(fn (array $row): int => strlen($row['entry']->module), $rows));

        // Room for the widest number, its dot and a space
        $labelWidth = strlen((string) count($rows)) + 2;
        $number = 0;

        foreach ($rows as ['entry' => $entry, 'from' => $from]) {
            $label = $entry->enabled ? ++$number . '.' : '-';
            $output->writeLine(
                '    '
                    . str_pad($label, $labelWidth)
                    . str_pad($entry->pluginClass, $classWidth + 3)
                    . str_pad($entry->module, $moduleWidth + 3)
                    . $this->decision($entry)
                    . ($from === null ? '' : ", from $from"),
            );
        }
    }

    /**
     * The lists a higher one replaced, as written, so a plugin that the list in charge left out can be seen.
     *
     * @param list<array{module: string, plugins: array<int, class-string>}> $lists
     */
    private function writeReplacedLists(
        array $lists,
        Output $output,
    ): void {
        foreach ($lists as ['module' => $module, 'plugins' => $plugins]) {
            $output->writeLine("    Replaced list of $module:");

            foreach ($plugins as $plugin) {
                $output->writeLine('       ' . ($plugin === OtherPlugins::class ? '(other plugins)' : $plugin));
            }
        }
    }

    /**
     * Who decided that the plugin is off, or where it runs and who turned it on.
     */
    private function decision(
        PluginChainEntry $entry,
    ): string {
        if (!$entry->enabled) {
            return "disabled by $entry->switchedBy";
        }

        $place = $entry->placedBy === null ? 'at the marker' : "placed by $entry->placedBy";

        return $entry->switchedBy === null ? $place : "$place, enabled by $entry->switchedBy";
    }
}
