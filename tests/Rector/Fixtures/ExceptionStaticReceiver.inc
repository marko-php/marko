<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\ExceptionStaticReceiver;

use Marko\Core\Exceptions\MarkoException;

class CartException extends MarkoException
{
    public static function missingItem(
        string $item,
        string $cart,
    ): static {
        return new static("$item is missing", "While reading $cart");
    }

    public static function inBoth(string $item): static
    {
        return static::missingItem($item, 'both');
    }

    public static function named(string $item): static
    {
        return new static(context: 'While reading', message: $item);
    }

    public static function partlyNamed(string $item): static
    {
        return new static($item, context: 'While reading');
    }

    public static function oneName(string $item): static
    {
        return new static(message: $item);
    }

    public static function namedFactory(string $item): static
    {
        return static::missingItem(cart: 'main', item: $item);
    }

    public static function oneNameFactory(string $item): static
    {
        return static::inBoth(item: $item);
    }
}

// Called on this class, `static` has other parameter names than the class the calls are written in.
class CheckoutException extends CartException
{
    public function __construct(
        string $item,
        string $cart = '',
    ) {
        parent::__construct(message: $item, context: $cart);
    }

    public static function missingItem(
        string $product,
        string $basket,
    ): static {
        return parent::missingItem(item: $product, cart: $basket);
    }
}
