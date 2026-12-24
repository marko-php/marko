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
        return new self($context, $suggestion);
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

$onlyContext = new OnlyContext('Gone', 'config');
$onlySuggestion = new OnlySuggestion('Gone', 'Set it');
$staticOnly = new StaticOnly('config', 'Set it');
$made = StaticOnly::make('config', 'Set it');
$factory = Carrier::of('config', 'Set it');
$carrier = new Carrier(context: 'config', suggestion: 'Set it');
$joined = $carrier->join('config', 'Set it');
