<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\SkippedOptional;

use Attribute;

function box(
    int $width,
    int $height = 2,
    int $depth = 3,
    int $weight = 4,
): array {
    return [$width, $height, $depth, $weight];
}

#[Attribute]
class Label
{
    public function __construct(
        public string $text,
        public string $color = 'black',
        public ?object $value = null,
    ) {}
}

class Money
{
    public function __construct(
        public int $amount,
        public string $currency,
    ) {}
}

#[Label(text: 'Shipping', value: new Money(amount: 5, currency: 'EUR'))]
class Parcel {}

box(width: 1, depth: 5);
box(1, weight: 9, depth: 5);
box(width: 1, height: 6, weight: 9);
box(depth: 5, width: 1);
box(1, depth: 5);
box(height: 6);
