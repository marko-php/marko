<?php

declare(strict_types=1);

namespace Marko\Notification\Database\Tests\Fixtures;

use Marko\Pagination\Config\PaginationConfig;

/**
 * The real PaginationConfig, for tests that build the repository by hand.
 */
class TestPaginationConfig
{
    public static function make(
        int $perPage = 15,
        int $maxPerPage = 100,
    ): PaginationConfig {
        return new PaginationConfig(
            perPage: $perPage,
            maxPerPage: $maxPerPage,
        );
    }
}
