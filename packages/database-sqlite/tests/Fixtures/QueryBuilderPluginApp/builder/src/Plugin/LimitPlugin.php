<?php

declare(strict_types=1);

namespace App\QueryBuilderPlugin\Plugin;

use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;
use Marko\Database\Query\QueryBuilderInterface;

#[Plugin(target: QueryBuilderInterface::class)]
class LimitPlugin
{
    /** @var array<int, int> */
    public static array $limits = [];

    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function limit(
        int $limit,
    ): array {
        self::$limits[] = $limit;

        return [1];
    }
}
