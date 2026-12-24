<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\ShadowedFunction;

function str_pad(
    int $length,
    string $string,
): string {
    return \str_pad($string, $length);
}

str_pad(string: 'a', length: 3);
\str_pad(string: 'a', length: 3);
