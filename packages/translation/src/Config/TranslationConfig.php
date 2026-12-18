<?php

declare(strict_types=1);

namespace Marko\Translation\Config;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('translation')]
readonly class TranslationConfig
{
    public function __construct(
        public string $locale,
        public string $fallbackLocale,
    ) {}
}
