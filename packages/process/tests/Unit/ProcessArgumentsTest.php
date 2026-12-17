<?php

declare(strict_types=1);

use Marko\Process\Exceptions\ProcessException;
use Marko\Process\ProcessArguments;
use Time\Duration;

it('rejects an invalid command or timeout', function (array $command, ?Duration $timeout): void {
    try {
        ProcessArguments::validate($command, $timeout);
        $this->fail('Expected a ProcessException.');
    } catch (ProcessException $exception) {
        expect($exception->getMessage())->not->toBe('')
            ->and($exception->getSuggestion())->not->toBe('');
    }
})->with([
    'empty list' => [[], null],
    'array that is not a list' => [['a' => 'git', 'b' => 'status'], null],
    'empty executable name' => [['', 'status'], null],
    'non-string argument' => [['git', 1], null],
    'argument with a NUL byte' => [['git', "a\0b"], null],
    'zero timeout' => [['git'], Duration::fromSeconds(0)],
    'negative timeout' => [['git'], Duration::fromSeconds(1)->negate()],
]);

it('accepts a valid command and timeout', function (): void {
    ProcessArguments::validate(['git', 'status', ''], Duration::fromSeconds(5));
    ProcessArguments::validate(['git'], null);

    expect(true)->toBeTrue();
});
