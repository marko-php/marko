<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\ContextWithoutThrowable;

use RuntimeException;

// Both methods, but nothing can be thrown.
class Advice
{
    public function __construct(
        private readonly string $context = '',
        private readonly string $suggestion = '',
    ) {}

    public static function about(
        string $context,
        string $suggestion,
    ): self {
        return new self(context: $context, suggestion: $suggestion);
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

class OnlyContextException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly string $context = '',
    ) {
        parent::__construct($message);
    }

    public function getContext(): string
    {
        return $this->context;
    }
}

class OnlySuggestionException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly string $suggestion = '',
    ) {
        parent::__construct($message);
    }

    public function getSuggestion(): string
    {
        return $this->suggestion;
    }
}

$named = new Advice(context: 'config', suggestion: 'Set it');
$positional = new Advice('config', 'Set it');
$factory = Advice::about(context: 'config', suggestion: 'Set it');
$onlyContext = new OnlyContextException(message: 'Gone', context: 'config');
$onlySuggestion = new OnlySuggestionException(message: 'Gone', suggestion: 'Set it');
