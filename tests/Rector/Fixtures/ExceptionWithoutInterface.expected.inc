<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\ExceptionWithoutInterface;

use RuntimeException;

// Like EnvException: a context and a suggestion, but no DetailedExceptionInterface.
class SettingException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly string $context = '',
        private readonly string $suggestion = '',
    ) {
        parent::__construct($message, 1);
    }

    public static function missing(
        string $key,
        string $file,
    ): self {
        return new self(message: $key, context: $file);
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

// Both methods are inherited.
class MissingSettingException extends SettingException {}

$named = new SettingException(message: 'Gone', context: 'config', suggestion: 'Set it');
$positional = new SettingException(message: 'Gone', context: 'config');
$factory = SettingException::missing(key: 'name', file: '.env');
$inherited = new MissingSettingException(message: 'Gone', suggestion: 'Set it');
$inheritedFactory = MissingSettingException::missing(key: 'name', file: '.env');
