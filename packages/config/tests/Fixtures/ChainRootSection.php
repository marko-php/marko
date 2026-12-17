<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('chain')]
readonly class ChainRootSection
{
    public function __construct(
        public OptionalLoopNode $node = new OptionalLoopNode(),
    ) {}
}
