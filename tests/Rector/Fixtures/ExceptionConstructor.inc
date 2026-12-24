<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\ExceptionConstructor;

use Marko\Core\Exceptions\MarkoException;

class CartException extends MarkoException
{
    public static function empty(): self
    {
        return new self(
            message: 'The cart is empty',
            context: 'While checking out',
        );
    }
}

$error = new CartException(message: 'The cart is gone', suggestion: 'Start a new one');
