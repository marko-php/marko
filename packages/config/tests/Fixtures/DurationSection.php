<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;
use Time\Duration;

#[ConfigSection('cache')]
readonly class DurationSection
{
    public function __construct(
        public Duration $ttl,
    ) {}
}
