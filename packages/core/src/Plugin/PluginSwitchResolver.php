<?php

declare(strict_types=1);

namespace Marko\Core\Plugin;

use Marko\Core\Container\BindingRegistry;
use Marko\Core\Exceptions\PluginException;

/**
 * Decides whether a plugin is on for one target method, and which module decided it.
 */
readonly class PluginSwitchResolver
{
    /**
     * @param array<PluginSwitchStatement> $statements
     * @return array{enabled: bool, switchedBy: ?string}
     * @throws PluginException When the statements of the highest tier disagree
     */
    public function resolve(
        array $statements,
        string $pluginClass,
        string $targetClass,
        string $method,
    ): array {
        $matching = array_values(array_filter(
            $statements,
            fn (PluginSwitchStatement $statement): bool => $statement->pluginClass === $pluginClass
                && (
                    $statement->targetClass === null
                    || (
                        $statement->targetClass === $targetClass
                        && $statement->method === $method
                    )
                ),
        ));

        if ($matching === []) {
            return ['enabled' => true, 'switchedBy' => null];
        }

        $highest = max(array_map($this->rank(?), $matching));
        $inCharge = array_values(array_filter(
            $matching,
            fn (PluginSwitchStatement $statement): bool => $this->rank($statement) === $highest,
        ));

        $byModule = [];

        foreach ($inCharge as $statement) {
            $byModule[$statement->module][] = $statement;
        }

        $answers = array_map(
            $this->answerOf(?, $targetClass, $method),
            $byModule,
        );

        if ($this->disagree($answers)) {
            throw PluginException::conflictingSwitches(
                pluginClass: $pluginClass,
                targetClass: $targetClass,
                method: $method,
                modules: array_keys($byModule),
            );
        }

        $decisive = array_first($answers);

        return ['enabled' => $decisive->enabled, 'switchedBy' => $decisive->module];
    }

    /**
     * The one statement that stands for a module: per-method beats whole-plugin.
     *
     * @param non-empty-list<PluginSwitchStatement> $statements The statements of one module
     * @throws PluginException When the module says both on and off at one level, also at the level that loses
     */
    private function answerOf(
        array $statements,
        string $targetClass,
        string $method,
    ): PluginSwitchStatement {
        $wholePlugin = [];
        $perMethod = [];

        foreach ($statements as $statement) {
            if ($statement->method === null) {
                $wholePlugin[] = $statement;
            } else {
                $perMethod[] = $statement;
            }
        }

        foreach ([$wholePlugin, $perMethod] as $level) {
            if ($this->disagree($level)) {
                throw PluginException::conflictingSwitches(
                    pluginClass: $level[0]->pluginClass,
                    targetClass: $targetClass,
                    method: $method,
                    modules: [$level[0]->module],
                    wholePlugin: $level[0]->method === null,
                );
            }
        }

        return $perMethod[0] ?? $wholePlugin[0];
    }

    /**
     * @param array<PluginSwitchStatement> $statements
     */
    private function disagree(
        array $statements,
    ): bool {
        return count(array_unique(array_column($statements, 'enabled'))) > 1;
    }

    /**
     * The source tier of the module that wrote a statement; an unknown source ranks as vendor.
     */
    private function rank(
        PluginSwitchStatement $statement,
    ): int {
        return BindingRegistry::SOURCE_PRIORITY[$statement->source] ?? 0;
    }
}
