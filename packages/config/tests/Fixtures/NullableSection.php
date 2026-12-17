<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('mailer')]
readonly class NullableSection
{
    public function __construct(
        public ?string $secret,
        public ?int $limit,
        public string $label,
    ) {}
}
