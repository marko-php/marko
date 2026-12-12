<?php

declare(strict_types=1);

namespace Marko\Notification\Database\Tests\Fixtures;

use Marko\Pagination\Config\PaginationConfig;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * The real PaginationConfig on a fake config repository, for tests that build the repository by hand.
 */
class TestPaginationConfig
{
    public static function make(
        int $perPage = 15,
        int $maxPerPage = 100,
    ): PaginationConfig {
        return new PaginationConfig(new FakeConfigRepository([
            'pagination.per_page' => $perPage,
            'pagination.max_per_page' => $maxPerPage,
        ]));
    }
}
