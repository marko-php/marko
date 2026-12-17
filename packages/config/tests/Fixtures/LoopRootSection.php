<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('tree')]
readonly class LoopRootSection
{
    public function __construct(
        public string $name,
        public LoopNode $node,
    ) {}
}
