<?php

declare(strict_types=1);

namespace Marko\Core\Module;

use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Exceptions\MissingDependencyException;
use Marko\Core\Exceptions\ModuleException;

class DependencyResolver
{
    /**
     * Resolve module dependencies and return modules in load order.
     *
     * Uses Kahn's algorithm for topological sorting.
     *
     * @param ModuleManifest[] $modules
     * @return ModuleManifest[]
     * @throws MissingDependencyException|CircularDependencyException|ModuleException
     */
    public function resolve(
        array $modules,
    ): array {
        // Index enabled modules by name; two of them with one name is a conflict
        $modulesByName = [];
        foreach ($modules as $module) {
            if (!$module->enabled) {
                continue;
            }

            $namesake = $modulesByName[$module->name] ?? null;

            // One directory found twice, as a path repository linked into vendor/ is, is one module
            if (
                $namesake !== null
                && !$this->isSameDirectory($namesake->path, $module->path)
            ) {
                throw ModuleException::duplicateModuleName(
                    moduleName: $module->name,
                    firstPath: $namesake->path,
                    secondPath: $module->path,
                );
            }

            $modulesByName[$module->name] = $module;
        }

        $enabledModules = array_values($modulesByName);
        $disabledNames = array_map(
            fn (ModuleManifest $m): string => $m->name,
            array_filter($modules, fn (ModuleManifest $m): bool => !$m->enabled),
        );

        // Validate that enabled modules don't require disabled modules
        // Note: We don't validate missing dependencies because they might be
        // regular Composer packages (like psr/container), not Marko modules
        foreach ($enabledModules as $module) {
            foreach (array_keys($module->require) as $dependency) {
                // If the dependency exists only as a disabled module, that's an error
                if (
                    !isset($modulesByName[$dependency])
                    && in_array($dependency, $disabledNames, true)
                ) {
                    throw MissingDependencyException::dependencyDisabled(
                        moduleName: $module->name,
                        dependencyName: $dependency,
                    );
                }
            }
        }

        // Build adjacency list and in-degree count
        // Edge from A -> B means A must be loaded before B
        $inDegree = [];
        $dependents = []; // dependents[A] = [B, C] means B and C depend on A (all edges)
        $requireDependents = []; // only hard require edges — used for cycle detection

        foreach ($enabledModules as $module) {
            $inDegree[$module->name] ??= 0;
            $dependents[$module->name] ??= [];
            $requireDependents[$module->name] ??= [];

            // Extract dependency names from require (associative array)
            $dependencies = array_keys($module->require);

            foreach ($dependencies as $dependency) {
                // Only consider dependencies that are in our module list
                if (isset($modulesByName[$dependency])) {
                    $inDegree[$module->name]++;
                    $dependents[$dependency][] = $module->name;
                    $requireDependents[$dependency][] = $module->name;
                }
            }

            // Handle sequence 'after' hints (soft ordering)
            // If module wants to load after X, X must load before this module
            foreach ($module->after as $afterModule) {
                if (isset($modulesByName[$afterModule])) {
                    $inDegree[$module->name]++;
                    $dependents[$afterModule][] = $module->name;
                }
            }

            // Handle sequence 'before' hints (soft ordering)
            // If module wants to load before X, this module must load before X
            foreach ($module->before as $beforeModule) {
                if (isset($modulesByName[$beforeModule])) {
                    $inDegree[$beforeModule] ??= 0;
                    $inDegree[$beforeModule]++;
                    $dependents[$module->name][] = $beforeModule;
                }
            }
        }

        // Kahn's algorithm: start with modules that have no dependencies
        $queue = [];
        foreach ($enabledModules as $module) {
            if ($inDegree[$module->name] === 0) {
                $queue[] = $module->name;
            }
        }

        $sorted = [];
        while (!empty($queue)) {
            $current = array_shift($queue);
            $sorted[] = $modulesByName[$current];

            foreach ($dependents[$current] as $dependent) {
                $inDegree[$dependent]--;
                if ($inDegree[$dependent] === 0) {
                    $queue[] = $dependent;
                }
            }
        }

        // Detect circular dependency: if not all enabled modules are sorted
        if (count($sorted) !== count($enabledModules)) {
            $cycle = $this->findCycle($enabledModules, $requireDependents);

            if ($cycle !== []) {
                throw CircularDependencyException::detected($cycle);
            }

            // No real cycle found — this is a soft-ordering (after/before) deadlock.
            // Compute the unsorted modules and their unmet ordering constraints.
            $sortedNames = array_map(fn (ModuleManifest $m) => $m->name, $sorted);
            $unsortedConstraints = [];

            foreach ($enabledModules as $module) {
                if (in_array($module->name, $sortedNames, true)) {
                    continue;
                }

                $unmet = [];

                foreach ($module->after as $afterModule) {
                    if (isset($modulesByName[$afterModule])) {
                        $unmet[] = "after:$afterModule";
                    }
                }

                foreach ($module->before as $beforeModule) {
                    if (isset($modulesByName[$beforeModule])) {
                        $unmet[] = "before:$beforeModule";
                    }
                }

                foreach (array_keys($module->require) as $dependency) {
                    if (
                        isset($modulesByName[$dependency])
                        && !in_array($dependency, $sortedNames, true)
                    ) {
                        $unmet[] = "require:$dependency";
                    }
                }

                $unsortedConstraints[$module->name] = $unmet;
            }

            throw MissingDependencyException::orderingDeadlock($unsortedConstraints);
        }

        return $sorted;
    }

    private function isSameDirectory(
        string $first,
        string $second,
    ): bool {
        $directory = realpath($first);

        return $first !== ''
            && $directory !== false
            && $directory === realpath($second);
    }

    /**
     * Find a cycle in the dependency graph using DFS.
     *
     * @param ModuleManifest[] $modules
     * @param array<string, string[]> $dependents
     * @return string[]
     */
    private function findCycle(
        array $modules,
        array $dependents,
    ): array {
        $visited = [];
        $recursionStack = [];
        $path = [];

        // Use regular closure with use() to capture by reference - arrow functions capture by value
        $hasCycle = array_any(
            $modules,
            function ($module) use ($dependents, &$visited, &$recursionStack, &$path) {
                return $this->detectCycleDfs($module->name, $dependents, $visited, $recursionStack, $path);
            },
        );

        if ($hasCycle) {
            return $path;
        }

        return [];
    }

    /**
     * @param array<string, string[]> $dependents
     * @param array<string, bool> $visited
     * @param array<string, bool> $recursionStack
     * @param string[] $path
     */
    private function detectCycleDfs(
        string $node,
        array $dependents,
        array &$visited,
        array &$recursionStack,
        array &$path,
    ): bool {
        $visited[$node] = true;
        $recursionStack[$node] = true;
        $path[] = $node;

        foreach ($dependents[$node] ?? [] as $dependent) {
            if (!isset($visited[$dependent])) {
                if ($this->detectCycleDfs($dependent, $dependents, $visited, $recursionStack, $path)) {
                    return true;
                }
            } elseif (isset($recursionStack[$dependent])) {
                // Found cycle, trim path to start at the cycle
                $cycleStart = array_search($dependent, $path);
                $path = array_slice($path, $cycleStart);
                $path[] = $dependent; // Add to show the cycle completes

                return true;
            }
        }

        array_pop($path);
        unset($recursionStack[$node]);

        return false;
    }
}
