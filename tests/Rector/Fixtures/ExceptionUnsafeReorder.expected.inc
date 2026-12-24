<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\ExceptionUnsafeReorder;

use Marko\Core\Exceptions\MarkoException;

class CartException extends MarkoException
{
    public static function missingItem(
        string $item,
        string $cart,
        string $hint,
    ): self {
        return new self(message: "$item is missing", context: $cart, suggestion: $hint);
    }
}

$moved = new CartException(message: 'Gone', suggestion: trim(' Retry '), context: trim(' Checkout '));
$factory = CartException::missingItem(item: 'Apple', hint: trim(' Retry '), cart: trim(' main '));
$skipped = new CartException(
    message: trim(' Gone '),
    // How to fix it
    suggestion: trim(' Retry '),
);
$named = new CartException(context: trim(' Checkout '), message: trim(' Gone '));
