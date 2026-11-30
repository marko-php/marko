<?php

declare(strict_types=1);

namespace Marko\Env\Exceptions;

use RuntimeException;
use Throwable;

/**
 * marko/env cannot depend on marko/core, so this mirrors the
 * MarkoException message/context/suggestion shape without extending it.
 */
class EnvException extends RuntimeException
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

    public static function reservedRequestHeaderName(
        string $name,
        string $file,
        int $lineNumber,
    ): self {
        return new self(
            message: "The .env file defines '$name', but names starting with HTTP_ are reserved.",
            context: "Defined on line $lineNumber of $file. Under CGI, PHP-FPM and mod_php a request header is exposed to PHP as an HTTP_* variable, so a client could set it.",
            suggestion: "Rename '$name' so it does not start with HTTP_.",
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
