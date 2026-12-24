<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\ExceptionFactory;

use Marko\Core\Exceptions\MarkoException;

class CartException extends MarkoException
{
    public static function missingItem(
        string $item,
        string $cart,
    ): static {
        return new static(message: "$item is missing", context: "While reading $cart");
    }

    public static function inBoth(string $item): static
    {
        return static::missingItem(item: $item, cart: 'both');
    }

    public static function inNone(string $item): static
    {
        return self::missingItem(item: $item, cart: 'none');
    }
}

$error = CartException::missingItem(item: 'Apple', cart: 'main');
