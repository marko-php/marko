<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('cache')]
readonly class DefaultedSection
{
    public function __construct(
        public string $driver,
        public int $retries = 3,
        public string $prefix = 'app',
    ) {}
}
