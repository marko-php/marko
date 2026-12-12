<?php

declare(strict_types=1);

namespace Marko\Admin\Discovery;

use Marko\Admin\Exceptions\AdminException;
use Marko\Core\Discovery\DiscoveryCacheContributorInterface;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Module\ModuleManifest;
use ReflectionException;

/**
 * Stores every discovered dashboard widget definition in the discovery cache, so a
 * cached boot registers widgets without scanning the modules or loading the widget
 * classes.
 */
readonly class DashboardWidgetCacheContributor implements DiscoveryCacheContributorInterface
{
    public const string KEY = 'dashboard_widgets';

    public function __construct(
        private DashboardWidgetDiscovery $dashboardWidgetDiscovery,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    /**
     * @param array<ModuleManifest> $modules
     * @return array<int, array{className: string, id: string, label: string, permission: string, sortOrder: int}>
     *
     * @throws AdminException|ModuleException|ReflectionException
     */
    public function compile(
        array $modules,
    ): array {
        return array_map(
            fn (DashboardWidgetDefinition $definition): array => [
                'className' => $definition->className,
                'id' => $definition->id,
                'label' => $definition->label,
                'permission' => $definition->permission,
                'sortOrder' => $definition->sortOrder,
            ],
            $this->dashboardWidgetDiscovery->discoverAll($modules),
        );
    }

    /**
     * Rebuild the widget definitions from a cached section.
     *
     * @param array<mixed> $section
     * @return array<int, DashboardWidgetDefinition>
     *
     * @throws DiscoveryCacheException
     */
    public function hydrate(
        array $section,
    ): array {
        $definitions = [];

        foreach ($section as $index => $record) {
            if (!is_array($record)) {
                throw DiscoveryCacheException::malformedSection(
                    self::KEY,
                    "dashboard widget $index must be an array",
                );
            }

            $sortOrder = $record['sortOrder'] ?? null;

            if (!is_int($sortOrder)) {
                throw DiscoveryCacheException::malformedSection(
                    self::KEY,
                    "dashboard widget $index.sortOrder must be an int",
                );
            }

            $definitions[] = new DashboardWidgetDefinition(
                className: $this->stringField($record, $index, 'className'),
                id: $this->stringField($record, $index, 'id'),
                label: $this->stringField($record, $index, 'label'),
                permission: $this->stringField($record, $index, 'permission'),
                sortOrder: $sortOrder,
            );
        }

        return $definitions;
    }

    /**
     * @param array<mixed> $record
     *
     * @throws DiscoveryCacheException
     */
    private function stringField(
        array $record,
        int|string $index,
        string $field,
    ): string {
        if (
            !isset($record[$field])
            || !is_string($record[$field])
        ) {
            throw DiscoveryCacheException::malformedSection(
                self::KEY,
                "dashboard widget $index.$field must be a string",
            );
        }

        return $record[$field];
    }
}
