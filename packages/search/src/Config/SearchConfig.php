<?php

declare(strict_types=1);

namespace Marko\Search\Config;

use Marko\Config\Attributes\ConfigSection;
use Marko\Search\Exceptions\SearchException;

#[ConfigSection('search')]
readonly class SearchConfig
{
    /**
     * @throws SearchException
     */
    public function __construct(
        public int $maxPerPage,
        public int $maxOffset,
    ) {
        if ($maxPerPage < 1) {
            throw SearchException::invalidMaxPerPage($maxPerPage);
        }
    }

    /**
     * Clamp a requested per-page value to between 1 and the configured max_per_page.
     */
    public function clampPerPage(
        int $requested,
    ): int {
        return clamp($requested, 1, $this->maxPerPage);
    }
}
