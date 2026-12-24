<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\FunctionCall;

function wrap(
    string $text,
    string $before,
    string $after,
): string {
    return $before . $text . $after;
}

wrap('title', '<h1>', '</h1>');
wrap('title', '<h2>', '</h2>');
str_pad('7', 3, '0');
explode(',', 'a,b');
