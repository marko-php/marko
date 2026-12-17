<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigKey;
use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('session')]
readonly class KeyedSection
{
    public function __construct(
        #[ConfigKey('cookie.same_site')] public string $sameSite,
        public string $driver,
    ) {}
}
