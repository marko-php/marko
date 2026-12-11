<?php

declare(strict_types=1);

namespace Marko\Search\Config;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Search\Exceptions\SearchException;

readonly class SearchConfig
{
    public function __construct(
        private ConfigRepositoryInterface $config,
    ) {}

    /**
     * @throws SearchException|ConfigNotFoundException
     */
    public function maxPerPage(): int
    {
        $maxPerPage = $this->config->getInt('search.max_per_page');

        if ($maxPerPage < 1) {
            throw SearchException::invalidMaxPerPage($maxPerPage);
        }

        return $maxPerPage;
    }

    /**
     * @throws ConfigNotFoundException
     */
    public function maxOffset(): int
    {
        return $this->config->getInt('search.max_offset');
    }

    /**
     * Clamp a requested per-page value to between 1 and the configured max_per_page.
     *
     * @throws SearchException|ConfigNotFoundException
     */
    public function clampPerPage(
        int $requested,
    ): int {
        return clamp($requested, 1, $this->maxPerPage());
    }
}
