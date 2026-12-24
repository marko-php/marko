<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\StaticCall;

class Money
{
    public function __construct(
        public int $amount,
        public string $currency,
    ) {}

    public static function make(
        int $amount,
        string $currency,
    ): self {
        return new self($amount, $currency);
    }
}

class Euro extends Money
{
    public function __construct(
        int $amount,
    ) {
        parent::__construct(amount: $amount, currency: 'EUR');
    }
}

Money::make(amount: 100, currency: 'USD');
