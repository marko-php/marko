<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\ExceptionMixed;

use Marko\Core\Exceptions\MarkoException;

class CartException extends MarkoException {}

class ItemsException extends MarkoException
{
    public function __construct(
        string $message,
        string ...$items,
    ) {
        parent::__construct(message: $message, context: implode(', ', $items));
    }
}

$a = new CartException(message: 'Gone', suggestion: 'Retry');
$b = new CartException(message: 'Gone', context: 'Checkout', suggestion: 'Retry');
$c = new CartException(message: 'Gone', context: 'Checkout');
$d = new CartException(message: 'Gone', code: 3);
$e = new CartException(message: trim(' Gone '), context: trim(' Checkout '));
$moved = new CartException(message: 'Gone', suggestion: trim(' Retry '), context: trim(' Checkout '));
$unknown = new CartException('Gone', reason: 'Empty');
$twice = new CartException('Gone', message: 'Lost');
$collected = new ItemsException('Gone', items: 'apple');
