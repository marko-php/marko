<?php

declare(strict_types=1);

namespace Marko\Core\Module;

use Marko\Core\Container\BindingRegistry;

/**
 * Ranks modules by where they come from, for config, templates and registration: vendor,
 * then modules/, then app/. An unknown or empty source ranks as vendor.
 */
readonly class ModulePriority
{
    /**
     * @param array<ModuleManifest> $modules In module load order
     * @return list<ModuleManifest> Lowest priority first: by source tier, then by load order
     */
    public function order(
        array $modules,
    ): array {
        $modules = array_values($modules);

        usort(
            $modules,
            fn (ModuleManifest $a, ModuleManifest $b): int => $this->tier($a) <=> $this->tier($b),
        );

        return $modules;
    }

    /**
     * @param array<ModuleManifest> $modules In module load order
     * @return list<ModuleManifest> Highest priority first: by source tier, then by load order
     */
    public function highestFirst(
        array $modules,
    ): array {
        $modules = array_values($modules);

        usort(
            $modules,
            fn (ModuleManifest $a, ModuleManifest $b): int => $this->tier($b) <=> $this->tier($a),
        );

        return $modules;
    }

    /**
     * The source tier of a module: the higher, the stronger.
     */
    public function tier(
        ModuleManifest $module,
    ): int {
        return BindingRegistry::SOURCE_PRIORITY[$module->source] ?? 0;
    }
}
