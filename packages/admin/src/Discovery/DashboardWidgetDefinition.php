<?php

declare(strict_types=1);

namespace Marko\Admin\Discovery;

readonly class DashboardWidgetDefinition
{
    public function __construct(
        public string $className,
        public string $id,
        public string $label,
        public string $permission,
        public int $sortOrder,
    ) {}
}
