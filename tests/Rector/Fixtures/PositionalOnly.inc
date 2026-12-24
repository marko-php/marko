<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\PositionalOnly;

class Greeter
{
    public function __construct(
        public string $greeting = 'Hello',
    ) {}

    public function greet(
        string $name,
        string $punctuation,
    ): string {
        return $this->greeting . ' ' . $name . $punctuation;
    }

    public static function make(
        string $greeting,
    ): self {
        return new self($greeting);
    }
}

function shout(
    string $text,
): string {
    return strtoupper($text);
}

$greeter = new Greeter('Hi');
$greeter->greet('World', '!');
$greeter?->greet('World', '?');
Greeter::make('Hey');
shout('hello');
array_map($greeter->greet(?, '!'), ['World']);
array_map(shout(...), ['hello']);
