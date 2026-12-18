<?php

declare(strict_types=1);

/**
 * @return array<string, list<string>> Each package with the Marko packages it requires
 */
function requireGraph(): array
{
    $graph = [];

    foreach (glob(dirname(__DIR__) . '/packages/*/composer.json') ?: [] as $file) {
        $composer = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $graph[$composer['name']] = array_values(array_filter(
            array_keys($composer['require'] ?? []),
            str_starts_with(?, 'marko/'),
        ));
    }

    return $graph;
}

/**
 * @param array<string, list<string>> $graph
 * @param list<string> $path The packages from the start to the current one
 * @param array<string, true> $done Packages already followed to the end without finding a cycle
 * @return list<string>|null The packages of the first cycle found, the first one repeated at the end
 */
function requireCycle(
    array $graph,
    string $package,
    array $path = [],
    array &$done = [],
): ?array {
    if (in_array($package, $path, true)) {
        return [...array_slice($path, (int) array_search($package, $path, true)), $package];
    }

    if (isset($done[$package])) {
        return null;
    }

    foreach ($graph[$package] ?? [] as $required) {
        $cycle = requireCycle($graph, $required, [...$path, $package], $done);

        if ($cycle !== null) {
            return $cycle;
        }
    }

    $done[$package] = true;

    return null;
}

it('has no cycle in the require graph of the packages', function (): void {
    $graph = requireGraph();
    $done = [];
    $cycles = [];

    foreach (array_keys($graph) as $package) {
        $cycle = requireCycle($graph, $package, done: $done);

        if ($cycle !== null) {
            $cycles[] = implode(' -> ', $cycle);
        }
    }

    expect($cycles)->toBeEmpty(implode("\n", $cycles));
});
