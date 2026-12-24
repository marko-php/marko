<?php

declare(strict_types=1);

namespace Marko\Security\Exceptions;

use Exception;
use Marko\Core\Exceptions\DetailedExceptionInterface;
use Throwable;

class SecurityException extends Exception implements DetailedExceptionInterface
{
    public function __construct(
        string $message,
        private readonly string $context = '',
        private readonly string $suggestion = '',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            $message,
            $code,
            $previous,
        );
    }

    public function getContext(): string
    {
        return $this->context;
    }

    public function getSuggestion(): string
    {
        return $this->suggestion;
    }
}
