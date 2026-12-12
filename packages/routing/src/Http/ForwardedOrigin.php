<?php

declare(strict_types=1);

namespace Marko\Routing\Http;

/**
 * What a trusted proxy says about the visitor. Null means that the headers say nothing usable about it.
 */
readonly class ForwardedOrigin
{
    public function __construct(
        public ?string $ip = null,
        public ?string $scheme = null,
        public ?string $host = null,
    ) {}
}
