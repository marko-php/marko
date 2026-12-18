<?php

declare(strict_types=1);

namespace Marko\View\Latte;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('view')]
readonly class LatteViewConfig
{
    public function __construct(
        public bool $strictTypes,
    ) {}
}
