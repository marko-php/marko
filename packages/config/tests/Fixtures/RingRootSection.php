<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('ring')]
readonly class RingRootSection
{
    public function __construct(
        public PingNode $ping,
    ) {}
}
