<?php

declare(strict_types=1);

namespace Marko\View\Twig;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('view')]
readonly class TwigViewConfig
{
    public function __construct(
        public string $cacheDirectory,
        public string $extension,
        public bool $autoRefresh,
        public bool $strictVariables,
        public string $autoescape,
        public bool $debug,
        public string $charset,
    ) {}
}
