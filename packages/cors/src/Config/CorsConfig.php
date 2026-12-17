<?php

declare(strict_types=1);

namespace Marko\Cors\Config;

use Marko\Config\Attributes\ConfigSection;
use Marko\Config\Attributes\ListOf;

#[ConfigSection('cors')]
readonly class CorsConfig
{
    /**
     * @param array<string> $paths Path patterns (no leading slash) CORS applies to; `*` matches any characters
     * @param array<string> $allowedOrigins
     * @param array<string> $allowedMethods
     * @param array<string> $allowedHeaders
     * @param array<string> $exposeHeaders
     */
    public function __construct(
        #[ListOf('string')] public array $paths,
        #[ListOf('string')] public array $allowedOrigins,
        #[ListOf('string')] public array $allowedMethods,
        #[ListOf('string')] public array $allowedHeaders,
        #[ListOf('string')] public array $exposeHeaders,
        public bool $supportsCredentials,
        public int $maxAge,
    ) {}
}
