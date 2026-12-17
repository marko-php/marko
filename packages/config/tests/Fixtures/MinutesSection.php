<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigKey;
use Marko\Config\Attributes\ConfigSection;
use Marko\Config\DurationUnit;
use Time\Duration;

#[ConfigSection('cache')]
readonly class MinutesSection
{
    public function __construct(
        #[ConfigKey(unit: DurationUnit::Minutes)] public Duration $ttl,
        #[ConfigKey('lock.timeout', unit: DurationUnit::Minutes)] public Duration $lockTimeout,
    ) {}
}
