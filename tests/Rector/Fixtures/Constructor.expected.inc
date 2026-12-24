<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\Constructor;

class Money
{
    public function __construct(
        public int $amount,
        public string $currency,
    ) {}

    public static function zero(): self
    {
        return new self(0, 'EUR');
    }

    public static function one(): static
    {
        return new static(1, 'EUR');
    }
}

class Price
{
    public function __construct(
        public Money $money,
        public string $label,
    ) {}
}

new Money(100, 'USD');
new Price(new Money(5, 'GBP'), 'Sale');
