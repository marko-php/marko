<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\DisagreeingSignatures;

class Point
{
    public static function make(
        int $x,
        int $y,
    ): array {
        return [$x, $y];
    }
}

class Flipped
{
    public static function make(
        int $y,
        int $x,
    ): array {
        return [$y, $x];
    }
}

class Renamed
{
    public static function make(
        int $x,
        int $height,
    ): array {
        return [$x, $height];
    }
}

class Twin
{
    public static function make(
        int $x,
        int $y,
    ): array {
        return [$x, $y];
    }
}

class Unrelated {}

function build(
    Point|Flipped $flipped,
    Point|Renamed $renamed,
    Point|Unrelated $partial,
    Point|Twin $agreeing,
): void {
    $flipped::make(x: 1, y: 2);
    $renamed::make(x: 1, y: 2);
    $partial::make(x: 1, y: 2);
    $agreeing::make(x: 1, y: 2);
    implode(separator: ',', array: ['a']);
    strtr(string: 'a', from: 'a', to: 'b');
}
