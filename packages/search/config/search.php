<?php

declare(strict_types=1);

return [
    // DatabaseSearchDriver clamps SearchCriteria::$perPage to between 1 and this value.
    'max_per_page' => 100,

    // DatabaseSearchDriver rejects a page whose row offset ((page - 1) * per-page) exceeds this value.
    'max_offset' => 10000,
];
