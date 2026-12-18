<?php

declare(strict_types=1);

namespace Marko\Amphp;

use Marko\Config\Attributes\ConfigSection;
use Marko\Config\Attributes\ListOf;

#[ConfigSection('amphp')]
readonly class AmphpConfig
{
    /**
     * @param array<int, string> $channels
     */
    public function __construct(
        public int $shutdownTimeout,
        #[ListOf('string')] public array $channels,
    ) {}
}
