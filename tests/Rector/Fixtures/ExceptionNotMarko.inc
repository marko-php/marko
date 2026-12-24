<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\ExceptionNotMarko;

use Marko\Core\Exceptions\MarkoException;
use RuntimeException;

// The name ends in Exception, but the class is not a Marko exception.
class PlainException extends RuntimeException
{
    public function __construct(
        string $message,
        int $code = 0,
    ) {
        parent::__construct(message: $message, code: $code);
    }
}

class CartException extends MarkoException
{
    public static function between(
        string $item,
        string $cart,
    ): self {
        return new self(message: $item, context: $cart);
    }
}

$runtime = new RuntimeException(message: 'Gone', code: 3);
$plain = new PlainException(message: 'Gone', code: 3);

// A call through a variable may reach a subclass with other parameter names.
function rethrow(CartException $error): CartException
{
    return $error::between(item: 'Apple', cart: 'main');
}
