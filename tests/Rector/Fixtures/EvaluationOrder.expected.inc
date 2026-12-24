<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\EvaluationOrder;

function mix(
    mixed $a = null,
    mixed $b = null,
    mixed $c = null,
): array {
    return [$a, $b, $c];
}

class Size
{
    public const int SMALL = 1;
}

function run(
    int $x,
    object $item,
): void {
    mix(c: $x, b: next_id(), a: $x);
    mix(b: $item->name, a: 1);
    mix(b: "id $item->name", a: 1);
    mix(b: [next_id()], a: 1);
    mix(b: [next_id() => 1], a: 1);
    mix(b: [...$item], a: 1);
    mix(b: new Size(), a: 1);
    mix(c: next_id(), a: next_id());
    mix(next_id(), next_id());
    mix(1.5, [PHP_INT_MAX, 'key' => Size::SMALL, __DIR__], -1);
    mix(function (): void {}, fn (): int => next_id(), $x);
}

function next_id(): int
{
    return 1;
}
