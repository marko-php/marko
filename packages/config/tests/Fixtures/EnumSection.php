<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('engine')]
readonly class EnumSection
{
    public function __construct(
        public Mode $mode,
        public Level $level,
    ) {}
}
