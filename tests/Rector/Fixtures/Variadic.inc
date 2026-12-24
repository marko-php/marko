<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\Variadic;

function tail(
    int $first,
    int ...$rest,
): array {
    return [$first, $rest];
}

tail(first: 1, rest: 2);
tail(first: 1, extra: 2);
tail(1, 2, extra: 3);
sprintf(format: '%s', values: 'x');
