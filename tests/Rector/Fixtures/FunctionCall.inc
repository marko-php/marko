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

wrap('title', before: '<h1>', after: '</h1>');
wrap(text: 'title', before: '<h2>', after: '</h2>');
str_pad('7', length: 3, pad_string: '0');
explode(separator: ',', string: 'a,b');
