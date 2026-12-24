<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\ExceptionConstructorNaming;

use Marko\Core\Exceptions\MarkoException;

class CartException extends MarkoException
{
    public static function empty(
        string $cart,
    ): self {
        return new self(
            "Cart $cart is empty",
            // Where it happened
            'While checking out',
            'Add an item first',
        );
    }
}

class ItemsException extends MarkoException
{
    public function __construct(
        string $message,
        string ...$items,
    ) {
        parent::__construct($message, 'While collecting items');
    }
}

$parts = ['Gone', 'While loading'];
$error = new CartException('The cart is gone', trim(' While loading '));
$items = new ItemsException('Missing items', 'apple', 'pear');
$unpacked = new CartException(...$parts);
