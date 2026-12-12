<?php

declare(strict_types=1);

namespace Marko\Admin\Contracts;

use Marko\Admin\Discovery\DashboardWidgetDefinition;
use Marko\Admin\Exceptions\AdminException;

interface DashboardWidgetRegistryInterface
{
    /**
     * Register a widget by its definition, without building it.
     *
     * @throws AdminException
     */
    public function registerDefinition(DashboardWidgetDefinition $definition): void;

    /**
     * Every definition by sortOrder, then registration order. Builds no widget.
     *
     * @return array<int, DashboardWidgetDefinition>
     */
    public function definitions(): array;

    /**
     * Build the widget through the container. Nothing is kept, so every call builds a new one.
     *
     * @throws AdminException
     */
    public function get(string $id): DashboardWidgetInterface;
}
