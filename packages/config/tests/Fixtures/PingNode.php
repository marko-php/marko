<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection]
readonly class PingNode
{
    public function __construct(
        public string $label,
        public PongNode $pong,
    ) {}
}
