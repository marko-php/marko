<?php

declare(strict_types=1);

namespace Marko\Config;

use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModulePriority;

/**
 * Orders module paths for config merging: source tier first (vendor, then
 * modules/, then app/), module load order within a tier. A later path
 * overrides an earlier one, so app config beats vendor config.
 */
readonly class ConfigModuleOrder
{
    public function __construct(
        private ModulePriority $modulePriority = new ModulePriority(),
    ) {}

    /**
     * @param array<ModuleManifest> $modules In module load order
     * @return list<string> Module paths, lowest priority first
     */
    public function paths(
        array $modules,
    ): array {
        return array_map(
            fn (ModuleManifest $module): string => $module->path,
            $this->modulePriority->order($modules),
        );
    }
}
