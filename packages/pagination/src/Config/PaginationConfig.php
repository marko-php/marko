<?php

declare(strict_types=1);

namespace Marko\Pagination\Config;

use Marko\Config\Attributes\ConfigSection;
use Marko\Pagination\Exceptions\PaginationException;

#[ConfigSection('pagination')]
readonly class PaginationConfig
{
    /**
     * @throws PaginationException
     */
    public function __construct(
        public int $perPage,
        public int $maxPerPage,
    ) {
        if ($maxPerPage < 1) {
            throw PaginationException::invalidMaxPerPage($maxPerPage);
        }
    }

    /**
     * Clamp a requested per-page value to the configured maximum.
     *
     * Returns a value between 1 and max_per_page.
     */
    public function clampPerPage(
        int $requested,
    ): int {
        return clamp($requested, 1, $this->maxPerPage);
    }
}
