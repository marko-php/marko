<?php

declare(strict_types=1);

namespace Marko\Core\Plugin;

/**
 * The default order of the plugged targets of an object, general first: interfaces, then classes.
 */
class PluginTargetOrder
{
    /**
     * Interfaces are taken one by one: of those that have no parent left among them, the one with the
     * lowest position. Classes keep the order they are given in.
     *
     * @param array<class-string, int> $firstPositions Each target, with the position of its first plugin
     *        in the registered definitions; classes in the order bound, real
     * @return list<class-string>
     */
    public static function order(
        array $firstPositions,
    ): array {
        $interfaces = array_filter($firstPositions, interface_exists(?), ARRAY_FILTER_USE_KEY);
        $classes = array_keys(array_diff_key($firstPositions, $interfaces));
        asort($interfaces);
        $remaining = array_keys($interfaces);
        $ordered = [];

        while ($remaining !== []) {
            $next = array_find(
                $remaining,
                fn (string $candidate): bool => !array_any(
                    $remaining,
                    fn (string $other): bool => is_subclass_of($candidate, $other),
                ),
            );
            $ordered[] = $next;
            $remaining = array_values(array_diff($remaining, [$next]));
        }

        return [...$ordered, ...$classes];
    }
}
