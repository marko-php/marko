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
        return new self(amount: 0, currency: 'EUR');
    }

    public static function one(): static
    {
        return new static(amount: 1, currency: 'EUR');
    }
}

class Price
{
    public function __construct(
        public Money $money,
        public string $label,
    ) {}
}

new Money(amount: 100, currency: 'USD');
new Price(money: new Money(amount: 5, currency: 'GBP'), label: 'Sale');
