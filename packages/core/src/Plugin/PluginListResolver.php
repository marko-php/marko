<?php

declare(strict_types=1);

namespace Marko\Core\Plugin;

use Marko\Core\Container\BindingRegistry;
use Marko\Core\Exceptions\PluginException;

/**
 * Picks the one order list in charge of each target, method, and timing.
 */
readonly class PluginListResolver
{
    /**
     * @param array<PluginListStatement> $statements
     * @return array<class-string, array<string, array<string, array{winner: PluginListStatement, replaced: list<PluginListStatement>}>>>
     * @throws PluginException When two lists of the highest tier are for one target, method, and timing
     */
    public function resolve(
        array $statements,
    ): array {
        $grouped = [];

        foreach ($statements as $statement) {
            $grouped[$statement->targetClass][$statement->method][$statement->timing][] = $statement;
        }

        return array_map(
            fn (array $methods): array => array_map(
                fn (array $timings): array => array_map($this->decide(?), $timings),
                $methods,
            ),
            $grouped,
        );
    }

    /**
     * @param non-empty-list<PluginListStatement> $statements The lists for one target, method, and timing
     * @return array{winner: PluginListStatement, replaced: list<PluginListStatement>}
     * @throws PluginException
     */
    private function decide(
        array $statements,
    ): array {
        $highest = max(array_map($this->rank(?), $statements));
        $inCharge = array_values(array_filter(
            $statements,
            fn (PluginListStatement $statement): bool => $this->rank($statement) === $highest,
        ));
        $winner = $inCharge[0];

        if (count($inCharge) > 1) {
            throw PluginException::conflictingLists(
                targetClass: $winner->targetClass,
                method: $winner->method,
                timing: $winner->timing,
                modules: array_map(fn (PluginListStatement $tied): string => $tied->module, $inCharge),
            );
        }

        return [
            'winner' => $winner,
            'replaced' => array_values(array_filter(
                $statements,
                fn (PluginListStatement $statement): bool => $statement !== $winner,
            )),
        ];
    }

    /**
     * The source tier of the module that wrote a list; an unknown source ranks as vendor.
     */
    private function rank(
        PluginListStatement $statement,
    ): int {
        return BindingRegistry::SOURCE_PRIORITY[$statement->source] ?? 0;
    }
}
