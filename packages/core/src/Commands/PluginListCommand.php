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

/** @noinspection PhpUnused */
#[Command(name: 'plugin:list', description: 'Show the plugins on each method, in run order')]
readonly class PluginListCommand implements CommandInterface
{
    public function __construct(
        private PluginArrangement $pluginArrangement,
        private PreferenceRegistry $preferenceRegistry,
    ) {}

    /**
     * @throws PreferenceConflictException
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
        $targets = array_replace_recursive($replacedLists, $chains);
        ksort($targets);
        $separator = '';

        foreach ($targets as $targetClass => $methods) {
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
                        $orderSetBy = $this->pluginArrangement->orderSetBy[$targetClass][$method][$timing] ?? null;
                        $output->writeLine(
                            $orderSetBy === null ? "  $timing" : "  $timing (order set by $orderSetBy)",
                        );
                        $this->writeChain($chains[$targetClass][$method][$timing] ?? [], $output);
                        $this->writeReplacedLists($replacedLists[$targetClass][$method][$timing] ?? [], $output);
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
     * @param list<PluginChainEntry> $chain Empty when no plugin acts there
     */
    private function writeChain(
        array $chain,
        Output $output,
    ): void {
        if ($chain === []) {
            return;
        }

        $classWidth = max(array_map(fn (PluginChainEntry $entry): int => strlen($entry->pluginClass), $chain));
        $moduleWidth = max(array_map(fn (PluginChainEntry $entry): int => strlen($entry->module), $chain));

        // Room for the widest number, its dot and a space
        $labelWidth = strlen((string) count($chain)) + 2;
        $number = 0;

        foreach ($chain as $entry) {
            $label = $entry->enabled ? ++$number . '.' : '-';
            $output->writeLine(
                '    '
                    . str_pad($label, $labelWidth)
                    . str_pad($entry->pluginClass, $classWidth + 3)
                    . str_pad($entry->module, $moduleWidth + 3)
                    . $this->decision($entry),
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
