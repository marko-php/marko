<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

/**
 * One change that breaks the public or protected API.
 */
readonly class BreakingChange
{
    /**
     * @param string $symbol `Acme\Post`, `Acme\Post::title()`, `Acme\Post::$title` or `Acme\Post::LIMIT`
     * @param string $message what happened to the symbol, such as `was removed`
     */
    public function __construct(
        public string $symbol,
        public string $message,
    ) {}
}
