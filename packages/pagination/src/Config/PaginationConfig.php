<?php

declare(strict_types=1);

namespace Marko\Pagination\Config;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Pagination\Exceptions\PaginationException;

readonly class PaginationConfig
{
    public function __construct(
        private ConfigRepositoryInterface $config,
    ) {}

    public function perPage(): int
    {
        return $this->config->getInt('pagination.per_page');
    }

    /**
     * @throws PaginationException|ConfigNotFoundException
     */
    public function maxPerPage(): int
    {
        $maxPerPage = $this->config->getInt('pagination.max_per_page');

        if ($maxPerPage < 1) {
            throw PaginationException::invalidMaxPerPage($maxPerPage);
        }

        return $maxPerPage;
    }

    /**
     * Clamp a requested per-page value to the configured maximum.
     *
     * Returns a value between 1 and max_per_page.
     *
     * @throws PaginationException|ConfigNotFoundException
     */
    public function clampPerPage(
        int $requested,
    ): int {
        return clamp($requested, 1, $this->maxPerPage());
    }
}
