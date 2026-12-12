<?php

declare(strict_types=1);

namespace Marko\Admin\Discovery;

use Marko\Admin\Exceptions\AdminException;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Module\ModuleRepositoryInterface;
use ReflectionException;

/**
 * The dashboard widget definitions for this boot, found once on the first call to all()
 * and kept for the rest of the process.
 */
class DiscoveredDashboardWidgets
{
    /** @var array<int, DashboardWidgetDefinition>|null */
    private ?array $definitions = null;

    public function __construct(
        private readonly CachedDiscovery $cachedDiscovery,
        private readonly DashboardWidgetCacheContributor $dashboardWidgetCacheContributor,
        private readonly DashboardWidgetDiscovery $dashboardWidgetDiscovery,
        private readonly ModuleRepositoryInterface $moduleRepository,
    ) {}

    /**
     * @return array<int, DashboardWidgetDefinition>
     *
     * @throws AdminException|DiscoveryCacheException|ModuleException|ReflectionException
     */
    public function all(): array
    {
        if ($this->definitions === null) {
            $section = $this->cachedDiscovery->section(DashboardWidgetCacheContributor::KEY);

            $this->definitions = $section !== null
                ? $this->dashboardWidgetCacheContributor->hydrate($section)
                : $this->dashboardWidgetDiscovery->discoverAll($this->moduleRepository->all());
        }

        return $this->definitions;
    }
}
