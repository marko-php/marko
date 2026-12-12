<?php

declare(strict_types=1);

use Marko\Admin\AdminSectionRegistry;
use Marko\Admin\Config\AdminConfig;
use Marko\Admin\Config\AdminConfigInterface;
use Marko\Admin\Contracts\AdminSectionRegistryInterface;
use Marko\Admin\Contracts\DashboardWidgetRegistryInterface;
use Marko\Admin\DashboardWidgetRegistry;
use Marko\Admin\Discovery\AdminSectionCacheContributor;
use Marko\Admin\Discovery\DashboardWidgetCacheContributor;
use Marko\Admin\Discovery\DiscoveredAdminSections;
use Marko\Admin\Discovery\DiscoveredDashboardWidgets;

return [
    'bindings' => [
        AdminConfigInterface::class => AdminConfig::class,
    ],
    'singletons' => [
        // Shared: sections registered at boot must be visible to every consumer.
        AdminSectionRegistryInterface::class => AdminSectionRegistry::class,
        // Shared: the section list is discovered (or read from the cache) once and
        // reused by marko/admin-auth to register the sections' permissions.
        DiscoveredAdminSections::class,
        // Shared: widgets registered at boot must be visible to every consumer.
        DashboardWidgetRegistryInterface::class => DashboardWidgetRegistry::class,
        // Shared: the widget list is discovered (or read from the cache) once.
        DiscoveredDashboardWidgets::class,
    ],
    'discovery' => [
        AdminSectionCacheContributor::class,
        DashboardWidgetCacheContributor::class,
    ],
    'boot' => function (
        DiscoveredAdminSections $discoveredAdminSections,
        AdminSectionRegistryInterface $adminSectionRegistry,
        DiscoveredDashboardWidgets $discoveredDashboardWidgets,
        DashboardWidgetRegistryInterface $dashboardWidgetRegistry,
    ): void {
        // Register definitions only: each section is built on first use, so boot and
        // CLI commands such as db:migrate never run a section's constructor.
        foreach ($discoveredAdminSections->all() as $definition) {
            $adminSectionRegistry->registerDefinition($definition);
        }

        // Widgets too: a widget is built only when the dashboard asks for it.
        foreach ($discoveredDashboardWidgets->all() as $definition) {
            $dashboardWidgetRegistry->registerDefinition($definition);
        }
    },
];
