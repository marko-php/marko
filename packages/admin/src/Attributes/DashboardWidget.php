<?php

declare(strict_types=1);

namespace Marko\Admin\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
readonly class DashboardWidget
{
    /**
     * @param string $permission Permission a user needs to see the widget; empty means every admin sees it
     */
    public function __construct(
        public string $id,
        public string $label,
        public string $permission = '',
        public int $sortOrder = 0,
    ) {}
}
