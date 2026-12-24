<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\ExceptionFactoryNaming;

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

    public static function inNone(string $item): static
    {
        return self::missingItem($item, 'none');
    }
}

class CheckoutException extends CartException
{
    public function __construct(
        string $message,
        string $context,
    ) {
        parent::__construct($message, $context);
    }

    public static function atPayment(string $item): static
    {
        return parent::missingItem($item, 'payment');
    }
}

$error = CartException::missingItem('Apple', 'main');
$first = CartException::missingItem(...);
$later = CartException::missingItem(?, 'main');
