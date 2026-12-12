<?php

declare(strict_types=1);

namespace Marko\CodeIndexer\Module;

use Marko\CodeIndexer\ValueObject\ModuleInfo;
use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Exceptions\MissingDependencyException;
use Marko\Core\Module\DependencyResolver;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModulePriority;

/**
 * Orders indexed modules the way the application orders the ones it boots, so
 * the first template found is the one the renderer picks.
 */
readonly class ModuleOrder
{
    public function __construct(
        private DependencyResolver $dependencyResolver = new DependencyResolver(),
        private ModulePriority $modulePriority = new ModulePriority(),
    ) {}

    /**
     * Enabled modules, the one that loads last first (core's load order,
     * grouped by source: vendor, modules, app).
     *
     * @param list<ModuleInfo> $modules
     * @return list<ModuleInfo>
     */
    public function strongestFirst(
        array $modules,
    ): array {
        $manifests = $this->inDiscoveryOrder(array_map($this->manifest(?), $modules));

        try {
            $loadOrder = $this->dependencyResolver->resolve($manifests);
        } catch (CircularDependencyException | MissingDependencyException) {
            // The index is best effort: a broken module graph keeps discovery order.
            $loadOrder = array_values(array_filter(
                $manifests,
                fn (ModuleManifest $manifest): bool => $manifest->enabled,
            ));
        }

        $byName = [];

        foreach ($modules as $module) {
            $byName[$module->name] = $module;
        }

        return array_map(
            fn (ModuleManifest $manifest): ModuleInfo => $byName[$manifest->name],
            array_reverse($this->modulePriority->order($loadOrder)),
        );
    }

    /**
     * Core lists each folder with scandir() and walks vendor/, modules/ and
     * app/ in turn. Comparing the path folder by folder gives the same order;
     * a '/' sorts before every other character.
     *
     * @param list<ModuleManifest> $manifests
     * @return list<ModuleManifest>
     */
    private function inDiscoveryOrder(
        array $manifests,
    ): array {
        usort(
            $manifests,
            fn (ModuleManifest $a, ModuleManifest $b): int => strcmp(
                strtr($a->path, '/', "\0"),
                strtr($b->path, '/', "\0"),
            ),
        );

        return $this->modulePriority->order($manifests);
    }

    private function manifest(
        ModuleInfo $module,
    ): ModuleManifest {
        $sequence = $module->manifest['sequence'] ?? [];

        return new ModuleManifest(
            name: $module->name,
            version: '0',
            enabled: ($module->manifest['enabled'] ?? true) !== false,
            require: $module->require,
            after: $this->names($sequence['after'] ?? null),
            before: $this->names($sequence['before'] ?? null),
            path: $module->path,
            source: $module->source,
        );
    }

    /** @return list<string> */
    private function names(
        mixed $value,
    ): array {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, is_string(?)));
    }
}
