<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('cors')]
readonly class ScalarSection
{
    /**
     * @param array<int, string> $allowedOrigins
     */
    public function __construct(
        public string $name,
        public int $port,
        public float $ratio,
        public bool $enabled,
        public array $allowedOrigins,
        public string $ipv6Prefix,
    ) {}
}
