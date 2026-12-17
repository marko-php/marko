<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('store')]
readonly class StoreSection
{
    public function __construct(
        public string $currency,
    ) {}
}
