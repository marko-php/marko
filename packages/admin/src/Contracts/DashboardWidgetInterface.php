<?php

declare(strict_types=1);

namespace Marko\Admin\Contracts;

/**
 * A box on the admin dashboard. Mark the class with #[DashboardWidget] to give it an
 * id, a label, an optional permission and a sort order.
 */
interface DashboardWidgetInterface
{
    /**
     * The widget's HTML. The dashboard prints it unescaped, so the widget escapes its own
     * output, normally by rendering a template.
     */
    public function render(): string;
}
