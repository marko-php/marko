<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\Unpacking;

function join_parts(
    string $first,
    string $second = '',
    string $third = '',
): string {
    return $first . $second . $third;
}

$parts = ['a'];

join_parts(...$parts);
join_parts(...$parts, second: 'b');
join_parts(...$parts, third: 'c');
