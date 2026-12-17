<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('media')]
readonly class DefaultedLimitsSection
{
    public function __construct(
        public string $driver,
        public LimitsSection $limits = new LimitsSection(maxWidth: 640, maxHeight: 480),
    ) {}
}
