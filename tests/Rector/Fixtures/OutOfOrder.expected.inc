<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\OutOfOrder;

class Money
{
    public function __construct(
        public int $amount,
        public string $currency,
        public bool $taxed,
    ) {}
}

new Money(
    // In cents.
    100,
    'USD',
    true,
);
