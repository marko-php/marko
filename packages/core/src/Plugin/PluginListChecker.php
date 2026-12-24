<?php

declare(strict_types=1);

namespace Marko\Core\Plugin;

use Error;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Core\Module\ModuleManifest;
use ReflectionException;

/**
 * Checks the order list in charge of a target method and timing.
 */
readonly class PluginListChecker
{
    public function __construct(
        private PluginStatementReader $statementReader = new PluginStatementReader(),
    ) {}

    /**
     * @param PluginListStatement $list The winning list: replaced lists are never checked
     * @param array<ModuleManifest> $modules
     * @param array<PluginDefinition> $definitions All discovered plugin definitions
     * @return PluginListStatement The list without the entries that are dropped without an error
     * @throws Error|ModuleException|PluginException|PreferenceConflictException|ReflectionException
     */
    public function check(
        PluginListStatement $list,
        array $modules,
        array $definitions,
        PreferenceRegistry $preferenceRegistry,
    ): PluginListStatement {
        $module = array_find(
            $modules,
            fn (ModuleManifest $module): bool => $module->name === $list->module,
        );

        $moduleFile = $module->modulePhpPath();
        $this->assertHasMarker($list, $moduleFile);
        $this->assertNamesEachOnce($list, $moduleFile);

        $kept = array_filter(
            $list->plugins,
            fn (string $plugin): bool => $plugin === OtherPlugins::class
                || $this->statementReader->keepsEntry(
                    $module,
                    $modules,
                    $plugin,
                    $definitions,
                    $preferenceRegistry,
                    $list->timing,
                    $list->targetClass,
                    $list->method,
                ),
        );

        return new PluginListStatement(
            $list->module,
            $list->source,
            $list->targetClass,
            $list->method,
            $list->timing,
            array_values($kept),
        );
    }

    /**
     * @throws PluginException
     */
    private function assertNamesEachOnce(
        PluginListStatement $list,
        string $moduleFile,
    ): void {
        $twice = array_find(
            $list->plugins,
            fn (string $plugin): bool => count(array_keys($list->plugins, $plugin, true)) > 1,
        );

        if ($twice !== null) {
            throw PluginException::duplicateListEntry(
                module: $list->module,
                moduleFile: $moduleFile,
                subject: $this->subject($list),
                entry: $twice === OtherPlugins::class ? 'OtherPlugins::class' : "'$twice'",
                line: $this->line($list, array_values(array_unique($list->plugins))),
            );
        }
    }

    /**
     * @throws PluginException
     */
    private function assertHasMarker(
        PluginListStatement $list,
        string $moduleFile,
    ): void {
        if (!in_array(OtherPlugins::class, $list->plugins, true)) {
            throw PluginException::listWithoutMarker(
                module: $list->module,
                moduleFile: $moduleFile,
                subject: $this->subject($list),
                line: $this->line($list, [...$list->plugins, OtherPlugins::class]),
            );
        }
    }

    /**
     * The list, as messages name it.
     */
    private function subject(
        PluginListStatement $list,
    ): string {
        return "'$list->timing' list for '$list->targetClass::$list->method()'";
    }

    /**
     * The module.php line that writes the list with the given entries.
     *
     * @param array<int, class-string> $plugins
     */
    private function line(
        PluginListStatement $list,
        array $plugins,
    ): string {
        $entries = implode(', ', array_map(
            fn (string $plugin): string => $plugin === OtherPlugins::class
                ? 'OtherPlugins::class'
                : "\\$plugin::class",
            $plugins,
        ));

        return "'plugins' => [\\$list->targetClass::class => "
            . "['$list->method' => ['$list->timing' => [$entries]]]]";
    }
}
