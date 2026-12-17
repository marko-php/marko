<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;
use Marko\Config\Attributes\ListOf;

#[ConfigSection('cors')]
readonly class ListSection
{
    /**
     * @param array<int, string> $paths
     * @param array<int, int> $ports
     * @param array<int, Mode> $modes
     */
    public function __construct(
        #[ListOf('string')] public array $paths,
        #[ListOf('int')] public array $ports,
        #[ListOf(Mode::class)] public array $modes,
    ) {}
}
