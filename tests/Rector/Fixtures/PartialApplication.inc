<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\PartialApplication;

function pad(
    string $text,
    int $length,
    string $with = ' ',
): string {
    return str_pad($text, $length, $with);
}

class Formatter
{
    public function format(
        string $text,
        int $length,
    ): string {
        return pad($text, $length);
    }
}

array_map(pad(?, length: 5), ['a']);
array_map(new Formatter()->format(?, length: 5), ['a']);
array_map(pad(...), ['a'], [5]);
