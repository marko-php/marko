<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('mail.smtp')]
readonly class SmtpSection
{
    public function __construct(
        public string $host,
    ) {}
}
