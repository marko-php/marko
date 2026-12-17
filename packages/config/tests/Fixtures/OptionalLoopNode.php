<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection]
readonly class OptionalLoopNode
{
    public function __construct(
        public ?OptionalLoopNode $next = null,
    ) {}
}
