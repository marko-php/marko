<?php

declare(strict_types=1);

namespace Marko\Core\Plugin;

use Error;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModulePriority;
use ReflectionException;

/**
 * Resolves the order of all plugins. Live boot and the cache compiler both use only this class.
 */
readonly class PluginArranger
{
    public function __construct(
        private ModulePriority $modulePriority = new ModulePriority(),
        private PluginStatementReader $statementReader = new PluginStatementReader(),
        private PluginListResolver $listResolver = new PluginListResolver(),
        private PluginListChecker $listChecker = new PluginListChecker(),
        private PluginSwitchResolver $switchResolver = new PluginSwitchResolver(),
    ) {}

    /**
     * @param array<ModuleManifest> $modules In module load order
     * @param array<string, array<PluginDefinition>> $definitionsByModule Keyed by the name of the module
     *        each definition was discovered in
     * @throws Error|ModuleException|PluginException|PreferenceConflictException|ReflectionException
     */
    public function arrange(
        array $modules,
        array $definitionsByModule,
        PreferenceRegistry $preferenceRegistry,
    ): PluginArrangement {
        ['definitions' => $definitions, 'moduleOf' => $moduleOf] = $this->inBaseOrder($modules, $definitionsByModule);
        $statements = $this->statementReader->read($modules, $definitions, $preferenceRegistry);
        ['lists' => $lists, 'orderSetBy' => $orderSetBy, 'replacedLists' => $replacedLists] = $this->winningLists(
            $statements['lists'],
            $modules,
            $definitions,
            $preferenceRegistry,
        );

        // Plugins by canonical target, and apart from that by each declared target that is replaced
        $members = [];
        $ofReplaced = [];

        foreach ($definitions as $definition) {
            $declared = $definition->targetClass;
            $targetClass = $preferenceRegistry->getPreference($declared) ?? $declared;
            $byTiming = ['before' => $definition->beforeMethods, 'after' => $definition->afterMethods];

            foreach ($byTiming as $timing => $methods) {
                foreach (array_keys($methods) as $method) {
                    $members[$targetClass][$method][$timing][] = $definition->pluginClass;
                }
            }

            if ($targetClass !== $declared) {
                $ofReplaced[$declared][$targetClass][] = $definition->pluginClass;
            }
        }

        $chains = [];
        $states = [];

        foreach ($members as $targetClass => $methods) {
            foreach ($methods as $method => $timings) {
                foreach (array_merge(...array_values($timings)) as $pluginClass) {
                    $states[$targetClass][$method][$pluginClass] ??= $this->switchResolver->resolve(
                        $statements['switches'],
                        $pluginClass,
                        $targetClass,
                        $method,
                    );
                }

                foreach ($timings as $timing => $pluginClasses) {
                    $chains[$targetClass][$method][$timing] = $this->chain(
                        $pluginClasses,
                        $lists[$targetClass][$method][$timing] ?? null,
                        $moduleOf,
                        $states[$targetClass][$method],
                    );
                }
            }
        }

        return new PluginArrangement(
            $this->activeDefinitions($definitions, $states, $preferenceRegistry),
            [...$chains, ...$this->replacedTargetChains($chains, $ofReplaced)],
            $orderSetBy,
            $replacedLists,
            $this->classLists($lists, $preferenceRegistry),
        );
    }

    /**
     * The winning lists of classes, which order every plugin of an object of the class, not only its own.
     *
     * @param array<class-string, array<string, array<string, PluginListStatement>>> $lists Keyed by
     *        canonical target
     * @return array<class-string, array<string, array<string, list<class-string>>>> Also keyed by each replaced
     *        class, since an object of it, such as one a closure builds, uses the list too
     * @throws PreferenceConflictException
     */
    private function classLists(
        array $lists,
        PreferenceRegistry $preferenceRegistry,
    ): array {
        $classLists = [];

        foreach ($lists as $targetClass => $methods) {
            if (interface_exists($targetClass)) {
                continue;
            }

            $ofClass = array_map(
                fn (array $timings): array => array_map(
                    fn (PluginListStatement $list): array => array_values($list->plugins),
                    $timings,
                ),
                $methods,
            );

            foreach ([$targetClass, ...$preferenceRegistry->replacedClasses($targetClass)] as $class) {
                $classLists[$class] = $ofClass;
            }
        }

        return $classLists;
    }

    /**
     * The order without any list: by source tier, then module load order, then plugin class name.
     *
     * @param array<ModuleManifest> $modules In module load order
     * @param array<string, array<PluginDefinition>> $definitionsByModule Keyed by module name
     * @return array{definitions: list<PluginDefinition>, moduleOf: array<class-string, string>}
     */
    private function inBaseOrder(
        array $modules,
        array $definitionsByModule,
    ): array {
        $definitions = [];
        $moduleOf = [];

        foreach ($this->modulePriority->order($modules) as $module) {
            $ofModule = $definitionsByModule[$module->name] ?? [];

            usort(
                $ofModule,
                fn (PluginDefinition $a, PluginDefinition $b): int => strcmp($a->pluginClass, $b->pluginClass),
            );

            foreach ($ofModule as $definition) {
                $definitions[] = $definition;
                $moduleOf[$definition->pluginClass] = $module->name;
            }
        }

        return ['definitions' => $definitions, 'moduleOf' => $moduleOf];
    }

    /**
     * The list in charge of each target, method and timing, checked, also for a method no plugin acts on.
     *
     * @param array<PluginListStatement> $statements
     * @param array<ModuleManifest> $modules
     * @param array<PluginDefinition> $definitions
     * @return array{
     *     lists: array<class-string, array<string, array<string, PluginListStatement>>>,
     *     orderSetBy: array<class-string, array<string, array<string, string>>>,
     *     replacedLists: array<class-string, array<string, array<string, list<array{module: string,
     *         plugins: array<int, class-string>}>>>>
     * }
     * @throws Error|ModuleException|PluginException|PreferenceConflictException|ReflectionException
     */
    private function winningLists(
        array $statements,
        array $modules,
        array $definitions,
        PreferenceRegistry $preferenceRegistry,
    ): array {
        $lists = [];
        $orderSetBy = [];
        $replacedLists = [];

        foreach ($this->listResolver->resolve($statements) as $targetClass => $methods) {
            foreach ($methods as $method => $timings) {
                foreach ($timings as $timing => ['winner' => $winner, 'replaced' => $replaced]) {
                    $lists[$targetClass][$method][$timing] = $this->listChecker->check(
                        $winner,
                        $modules,
                        $definitions,
                        $preferenceRegistry,
                    );
                    $orderSetBy[$targetClass][$method][$timing] = $winner->module;

                    foreach ($replaced as $list) {
                        $replacedLists[$targetClass][$method][$timing][] = [
                            'module' => $list->module,
                            'plugins' => $list->plugins,
                        ];
                    }
                }
            }
        }

        return ['lists' => $lists, 'orderSetBy' => $orderSetBy, 'replacedLists' => $replacedLists];
    }

    /**
     * What to register: every definition without the methods it is off on, followed by its copy on the
     * final Preference replacement of its target. The copy is made here and nowhere else.
     *
     * @param array<PluginDefinition> $definitions All discovered definitions, in base order
     * @param array<class-string, array<string, array<class-string, array{enabled: bool,
     *        switchedBy: ?string}>>> $states Keyed by canonical target, method and plugin
     * @return list<PluginDefinition>
     * @throws PluginException|PreferenceConflictException When an active plugin's target is replaced by a
     *         class that is not a subtype of it
     */
    private function activeDefinitions(
        array $definitions,
        array $states,
        PreferenceRegistry $preferenceRegistry,
    ): array {
        $active = [];

        foreach ($definitions as $definition) {
            $declared = $definition->targetClass;
            $targetClass = $preferenceRegistry->getPreference($declared) ?? $declared;
            $isOn = fn (string $method): bool => $states[$targetClass][$method][$definition->pluginClass]['enabled'];
            $before = array_filter($definition->beforeMethods, $isOn, ARRAY_FILTER_USE_KEY);
            $after = array_filter($definition->afterMethods, $isOn, ARRAY_FILTER_USE_KEY);

            // A definition that never had a method stays, so the registry still checks its target
            $switchedOff = $before !== $definition->beforeMethods
                || $after !== $definition->afterMethods;

            if (
                $switchedOff
                && $before === []
                && $after === []
            ) {
                continue;
            }

            $active[] = new PluginDefinition($definition->pluginClass, $declared, $before, $after);

            if ($targetClass !== $declared) {
                if (!is_a($targetClass, $declared, true)) {
                    throw PluginException::replacementNotSubtype(
                        pluginClass: $definition->pluginClass,
                        targetClass: $declared,
                        replacement: $targetClass,
                    );
                }

                $active[] = new PluginDefinition($definition->pluginClass, $targetClass, $before, $after);
            }
        }

        return $active;
    }

    /**
     * Plugins the list does not name run at its marker; without a list, all of them are at the marker.
     *
     * @param list<class-string> $pluginClasses The plugins of one target method and timing, in base order
     * @param array<class-string, string> $moduleOf The module each plugin belongs to
     * @param array<class-string, array{enabled: bool, switchedBy: ?string}> $states Whether each plugin is
     *        on for this method
     * @return list<PluginChainEntry> In run order, plugins that are off included
     */
    private function chain(
        array $pluginClasses,
        ?PluginListStatement $list,
        array $moduleOf,
        array $states,
    ): array {
        $names = $list->plugins ?? [OtherPlugins::class];
        $unnamed = array_values(array_diff($pluginClasses, $names));
        $chain = [];

        foreach ($names as $name) {
            $here = match (true) {
                $name === OtherPlugins::class => $unnamed,
                in_array($name, $pluginClasses, true) => [$name],
                default => [],
            };

            foreach ($here as $pluginClass) {
                $chain[] = new PluginChainEntry(
                    pluginClass: $pluginClass,
                    module: $moduleOf[$pluginClass],
                    enabled: $states[$pluginClass]['enabled'],
                    placedBy: $name === OtherPlugins::class ? null : $list->module,
                    switchedBy: $states[$pluginClass]['switchedBy'],
                );
            }
        }

        return $chain;
    }

    /**
     * The chain of a replaced target is the chain of its replacement, reduced to the plugins declared on
     * it, so lists and switches are resolved once.
     *
     * @param array<class-string, array<string, array<string, list<PluginChainEntry>>>> $chains Keyed by
     *        canonical target
     * @param array<class-string, array<class-string, list<class-string>>> $ofReplaced The plugins declared on
     *        each replaced target, keyed by that target and its canonical target
     * @return array<class-string, array<string, array<string, list<PluginChainEntry>>>> Keyed by replaced target
     */
    private function replacedTargetChains(
        array $chains,
        array $ofReplaced,
    ): array {
        $reduced = [];

        foreach ($ofReplaced as $declared => $canonical) {
            foreach ($canonical as $targetClass => $pluginClasses) {
                foreach ($chains[$targetClass] ?? [] as $method => $timings) {
                    foreach ($timings as $timing => $chain) {
                        $entries = array_values(array_filter(
                            $chain,
                            fn (PluginChainEntry $entry): bool => in_array($entry->pluginClass, $pluginClasses, true),
                        ));

                        if ($entries !== []) {
                            $reduced[$declared][$method][$timing] = $entries;
                        }
                    }
                }
            }
        }

        return $reduced;
    }
}
