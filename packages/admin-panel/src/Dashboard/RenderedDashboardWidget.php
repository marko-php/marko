<?php

declare(strict_types=1);

namespace Marko\AdminPanel\Dashboard;

/**
 * A dashboard widget ready to print. $html is always printable, also when the widget failed.
 */
readonly class RenderedDashboardWidget
{
    public function __construct(
        public string $id,
        public string $label,
        public string $html,
    ) {}
}
