<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\ExceptionOneArgument;

use Marko\Core\Exceptions\MarkoException;

class CartException extends MarkoException
{
    public static function missingItem(
        string $item,
        string $cart = 'main',
    ): self {
        return new self(message: "$item is missing from $cart");
    }

    public static function none(): self
    {
        return new self('The cart is empty');
    }
}

$named = CartException::missingItem(item: 'Apple');
$positional = CartException::missingItem('Apple');
$skipped = CartException::missingItem(cart: 'main');
$none = CartException::none();
