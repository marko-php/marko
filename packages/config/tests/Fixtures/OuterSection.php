<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('outer')]
readonly class OuterSection
{
    public function __construct(
        public InnerSection $inner = new InnerSection(new LeafSection(depth: 0)),
    ) {}
}
