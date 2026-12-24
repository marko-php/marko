<?php

declare(strict_types=1);

namespace Marko\Admin;

use Marko\Admin\Contracts\DashboardWidgetInterface;
use Marko\Admin\Contracts\DashboardWidgetRegistryInterface;
use Marko\Admin\Discovery\DashboardWidgetDefinition;
use Marko\Admin\Exceptions\AdminException;
use Marko\Core\Container\ContainerInterface;
use Throwable;

/**
 * Holds the dashboard widget definitions, keyed by id.
 */
class DashboardWidgetRegistry implements DashboardWidgetRegistryInterface
{
    /** @var array<string, DashboardWidgetDefinition> */
    private array $definitions = [];

    public function __construct(
        private readonly ContainerInterface $container,
    ) {}

    /**
     * @throws AdminException
     */
    public function registerDefinition(
        DashboardWidgetDefinition $definition,
    ): void {
        $existing = $this->definitions[$definition->id] ?? null;

        if ($existing !== null) {
            throw AdminException::duplicateWidget(
                id: $definition->id,
                existingClass: $existing->className,
                duplicateClass: $definition->className,
            );
        }

        $this->definitions[$definition->id] = $definition;
    }

    /**
     * usort() is stable, so widgets with the same sort order keep their registration order.
     */
    public function definitions(): array
    {
        $definitions = array_values($this->definitions);

        usort(
            $definitions,
            fn (DashboardWidgetDefinition $a, DashboardWidgetDefinition $b): int => $a->sortOrder <=> $b->sortOrder,
        );

        return $definitions;
    }

    /**
     * Builds the widget through the container on every call and keeps nothing: a widget
     * shows per-request data, so a long-running worker must not reuse one.
     *
     * @throws AdminException
     */
    public function get(
        string $id,
    ): DashboardWidgetInterface {
        $definition = $this->definitions[$id] ?? throw AdminException::widgetNotFound($id);

        if (!class_exists($definition->className)) {
            throw AdminException::widgetClassNotFound($definition->className);
        }

        if (!is_subclass_of($definition->className, DashboardWidgetInterface::class)) {
            throw AdminException::widgetMustImplementInterface($definition->className);
        }

        try {
            $widget = $this->container->get($definition->className);
        } catch (Throwable $e) {
            throw AdminException::widgetBuildFailed(id: $id, className: $definition->className, previous: $e);
        }

        // A Preference can swap the class for one that no longer implements the interface.
        if (!$widget instanceof DashboardWidgetInterface) {
            throw AdminException::widgetMustImplementInterface($definition->className);
        }

        return $widget;
    }
}
