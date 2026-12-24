<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\TextCarrierNot;

class OnlyContext
{
    public function __construct(
        public string $message,
        public string $context,
    ) {}
}

class OnlySuggestion
{
    public function __construct(
        public string $message,
        public string $suggestion,
    ) {}
}

// Both names, but on a method that is not the constructor.
class StaticOnly
{
    public function __construct(
        public string $first,
        public string $second,
    ) {}

    public static function make(
        string $context,
        string $suggestion,
    ): self {
        return new self(first: $context, second: $suggestion);
    }
}

// Only its constructor calls are named.
class Carrier
{
    public function __construct(
        public string $context,
        public string $suggestion,
    ) {}

    public static function of(
        string $first,
        string $second,
    ): self {
        return new static($first, $second);
    }

    public function join(
        string $first,
        string $second,
    ): string {
        return $first . $second;
    }
}

$onlyContext = new OnlyContext(message: 'Gone', context: 'config');
$onlySuggestion = new OnlySuggestion(message: 'Gone', suggestion: 'Set it');
$staticOnly = new StaticOnly(first: 'config', second: 'Set it');
$made = StaticOnly::make(context: 'config', suggestion: 'Set it');
$factory = Carrier::of(first: 'config', second: 'Set it');
$carrier = new Carrier('config', 'Set it');
$joined = $carrier->join(first: 'config', second: 'Set it');
