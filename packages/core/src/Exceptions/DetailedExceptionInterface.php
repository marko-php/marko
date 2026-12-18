<?php

declare(strict_types=1);

namespace Marko\Core\Exceptions;

use Throwable;

/**
 * An exception that says where it happened and how to fix it, whatever class it extends.
 */
interface DetailedExceptionInterface extends Throwable
{
    public function getContext(): string;

    public function getSuggestion(): string;
}
