<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection]
readonly class InnerSection
{
    public function __construct(
        public LeafSection $leaf,
    ) {}
}
