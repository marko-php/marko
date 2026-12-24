<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\ExceptionInterfaceOnly;

use JsonException;
use Marko\Core\Exceptions\DetailedExceptionInterface;

class PayloadException extends JsonException implements DetailedExceptionInterface
{
    public function __construct(
        string $message,
        private readonly string $context = '',
        private readonly string $suggestion = '',
    ) {
        parent::__construct(message: $message, code: 4);
    }

    public static function unreadable(): self
    {
        return new self('The payload is unreadable', 'While decoding it');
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
