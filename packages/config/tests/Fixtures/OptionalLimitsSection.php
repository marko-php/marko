<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('media')]
readonly class OptionalLimitsSection
{
    public function __construct(
        public ?LimitsSection $limits,
    ) {}
}
