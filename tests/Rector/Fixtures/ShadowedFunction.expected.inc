<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\ShadowedFunction;

function str_pad(
    int $length,
    string $string,
): string {
    return \str_pad($string, $length);
}

str_pad(3, 'a');
\str_pad('a', 3);
