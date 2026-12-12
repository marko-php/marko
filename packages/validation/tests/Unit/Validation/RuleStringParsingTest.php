<?php

declare(strict_types=1);

use Marko\Validation\Rules\Max;
use Marko\Validation\Validation\Validator;

it('accepts a regex rule containing a comma in an array', function (): void {
    $validator = new Validator();
    $rules = ['a' => ['regex:/^\d{2,4}$/']];

    expect($validator->passes(['a' => '123'], $rules))->toBeTrue()
        ->and($validator->passes(['a' => '12345'], $rules))->toBeFalse();
});

it('accepts a regex rule containing a comma in a pipe-delimited string', function (): void {
    $validator = new Validator();
    $rules = ['a' => 'required|regex:/^\d{2,4}$/'];

    expect($validator->passes(['a' => '123'], $rules))->toBeTrue()
        ->and($validator->passes(['a' => '12345'], $rules))->toBeFalse();
});

it(
    'tells the developer to use an array when a pattern in a rule string contains a pipe',
    function (string|array $rules): void {
        $thrown = null;

        try {
            new Validator()->passes(['a' => 'b'], ['a' => $rules]);
        } catch (InvalidArgumentException $e) {
            $thrown = $e->getMessage();
        }

        expect($thrown)->toContain("The regex rule's pattern /^(a does not compile:")
            ->toContain("must be its own entry in an array of rules, e.g. ['required', 'regex:/^(a|b)\$/']")
            ->not->toContain('Unknown validation rule');
    },
)->with([
    'plain string' => ['regex:/^(a|b)$/'],
    'piped string inside an array' => [['required|regex:/^(a|b)$/']],
]);

it('throws for a pattern that does not compile', function (string|array $rules): void {
    $thrown = null;

    try {
        new Validator()->passes(['a' => 'x'], ['a' => $rules]);
    } catch (InvalidArgumentException $e) {
        $thrown = $e->getMessage();
    }

    expect($thrown)->toContain("The regex rule's pattern /^(a/ does not compile: ")
        ->toContain('missing closing parenthesis')
        ->not->toContain('array of rules')
        ->not->toContain('is one pattern');
})->with([
    'single string' => ['regex:/^(a/'],
    'array entry' => [['regex:/^(a/']],
]);

it(
    'tells the developer to separate the rules when a regex entry in an array also holds another rule',
    function (): void {
        $thrown = null;

        try {
            new Validator()->passes(['a' => 'a'], ['a' => ['regex:/^a$/|required']]);
        } catch (InvalidArgumentException $e) {
            $thrown = $e->getMessage();
        }

        expect($thrown)->toContain("The regex rule's pattern /^a$/|required does not compile: ")
            ->toContain('is one pattern, so other rules go in their own entries')
            ->not->toContain('must be its own entry');
    },
);

it('raises no PHP warning for a pattern that does not compile', function (): void {
    $warnings = [];
    set_error_handler(function (int $errno, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        new Validator()->passes(['a' => 'x'], ['a' => ['regex:/^(a/']]);
    } catch (InvalidArgumentException) {
        // expected: the loud error replaces the warning
    } finally {
        restore_error_handler();
    }

    expect($warnings)->toBeEmpty();
});

it('uses the whole date format when it contains a comma', function (): void {
    $validator = new Validator();
    $rules = ['a' => 'date:M j, Y'];

    expect($validator->passes(['a' => 'Jan 2, 2026'], $rules))->toBeTrue()
        ->and($validator->passes(['a' => 'Jan 2'], $rules))->toBeFalse();
});

it(
    'throws when the rules of a field are null or an unsupported type',
    function (mixed $rules, string $type): void {
        $thrown = null;

        try {
            new Validator()->passes(['a' => 'x'], ['a' => $rules]);
        } catch (InvalidArgumentException $e) {
            $thrown = $e->getMessage();
        }

        expect($thrown)->toContain('Invalid rules for the a field: ')
            ->toContain("got $type")
            ->toContain('use [] for a field without rules');
    },
)->with([
    'null' => [null, 'null'],
    'bool' => [true, 'bool'],
    'int' => [5, 'int'],
    'object' => [new stdClass(), 'stdClass'],
]);

it(
    'throws when a list of rules contains something that is not a rule',
    function (mixed $entry, string $type): void {
        $thrown = null;

        try {
            new Validator()->passes(['a' => 'x'], ['a' => ['required', $entry]]);
        } catch (InvalidArgumentException $e) {
            $thrown = $e->getMessage();
        }

        expect($thrown)->toContain('Invalid rules for the a field: ')
            ->toContain("got $type");
    },
)->with([
    'object' => [new stdClass(), 'stdClass'],
    'null' => [null, 'null'],
    'nested array' => [['required'], 'array'],
]);

it('suggests array_filter when a list of rules contains null', function (): void {
    $message = static function (mixed $entry): string {
        try {
            new Validator()->passes(['a' => 'x'], ['a' => [$entry]]);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return '';
    };
    $condition = false;

    expect($message($condition ? 'required' : null))->toContain('array_filter()')
        ->and($message(new stdClass()))->not->toContain('array_filter()')
        ->and($message(new stdClass()))->toContain('stdClass');
});

it('throws when a rule is missing its parameter', function (string $rule, string $message): void {
    $thrown = null;

    try {
        new Validator()->passes(['a' => 'x'], ['a' => $rule]);
    } catch (InvalidArgumentException $e) {
        $thrown = $e->getMessage();
    }

    expect($thrown)->toContain("Invalid rules for the a field: $message");
})->with([
    'min' => ['min', 'The min rule needs a number, e.g. min:5'],
    'min:' => ['min:', 'The min rule needs a number, e.g. min:5'],
    'max' => ['max', 'The max rule needs a number, e.g. max:255'],
    'max:' => ['max:', 'The max rule needs a number, e.g. max:255'],
    'between' => ['between', 'The between rule needs a minimum and maximum number, e.g. between:1,100'],
    'between:' => ['between:', 'The between rule needs a minimum and maximum number, e.g. between:1,100'],
    'between:1' => ['between:1', 'The between rule needs a minimum and maximum number, e.g. between:1,100'],
    'regex' => ['regex', 'The regex rule needs a pattern, e.g. regex:/^\d{3}$/'],
    'regex:' => ['regex:', 'The regex rule needs a pattern, e.g. regex:/^\d{3}$/'],
    'same' => ['same', 'The same rule needs a field, e.g. same:other_field'],
    'same:' => ['same:', 'The same rule needs a field, e.g. same:other_field'],
    'different' => ['different', 'The different rule needs a field, e.g. different:other_field'],
    'different:' => ['different:', 'The different rule needs a field, e.g. different:other_field'],
    'in' => ['in', 'The in rule needs at least one value, e.g. in:draft,published'],
    'in:' => ['in:', 'The in rule needs at least one value, e.g. in:draft,published'],
    'not_in' => ['not_in', 'The not_in rule needs at least one value, e.g. not_in:admin,root'],
    'not_in:' => ['not_in:', 'The not_in rule needs at least one value, e.g. not_in:admin,root'],
]);

it('throws when min, max or between gets something that is not a number', function (string $rule, string $name): void {
    $thrown = null;

    try {
        new Validator()->passes(['a' => 'x'], ['a' => $rule]);
    } catch (InvalidArgumentException $e) {
        $thrown = $e->getMessage();
    }

    expect($thrown)->toContain("Invalid rules for the a field: The $name rule needs a ");
})->with([
    'min' => ['min:abc', 'min'],
    'max' => ['max:abc', 'max'],
    'between' => ['between:1,abc', 'between'],
]);

it('names the field when a rule string is invalid', function (): void {
    $thrown = null;

    try {
        new Validator()->passes(['items' => [['name' => 'x']]], ['items.*.name' => 'required|bogus']);
    } catch (InvalidArgumentException $e) {
        $thrown = $e;
    }

    expect($thrown?->getMessage())->toBe('Invalid rules for the items.*.name field: Unknown validation rule: bogus')
        ->and($thrown?->getPrevious())->toBeInstanceOf(InvalidArgumentException::class)
        ->and($thrown?->getPrevious()?->getMessage())->toBe('Unknown validation rule: bogus');
});

it('throws for an invalid rule when the field is empty', function (mixed $rules): void {
    expect(fn () => new Validator()->passes(['a' => ''], ['a' => $rules]))
        ->toThrow(InvalidArgumentException::class, 'Invalid rules for the a field: ');
})->with([
    'null' => [null],
    'unsupported entry' => [[new stdClass()]],
    'missing parameter' => ['min'],
    'pattern that does not compile' => [['regex:/^(a/']],
]);

it('throws for an invalid rule when a wildcard matches nothing', function (mixed $rules): void {
    expect(fn () => new Validator()->passes([], ['items.*.name' => $rules]))
        ->toThrow(InvalidArgumentException::class, 'Invalid rules for the items.*.name field: ');
})->with([
    'null' => [null],
    'unsupported entry' => [[new stdClass()]],
    'missing parameter' => ['min'],
    'pattern that does not compile' => [['regex:/^(a/']],
]);

it('still treats a date rule with an empty format as any date', function (string $rule): void {
    $validator = new Validator();

    expect($validator->passes(['a' => '2026-01-02'], ['a' => $rule]))->toBeTrue()
        ->and($validator->passes(['a' => 'Jan 2, 2026'], ['a' => $rule]))->toBeTrue()
        ->and($validator->passes(['a' => 'not a date'], ['a' => $rule]))->toBeFalse();
})->with(['date', 'date:']);

it('still splits pipe-delimited strings inside an array', function (): void {
    $validator = new Validator();
    $rules = ['a' => ['required|string', new Max(5)], 'b' => ['required | max:5']];

    expect($validator->passes(['a' => 'abc', 'b' => 'abc'], $rules))->toBeTrue()
        ->and($validator->validate(['a' => '', 'b' => 'abcdef'], $rules)->get('a'))->not->toBeEmpty()
        ->and($validator->validate(['a' => 'abcdef', 'b' => 'abc'], $rules)->get('a'))->not->toBeEmpty()
        ->and($validator->validate(['a' => 'abc', 'b' => 'abcdef'], $rules)->get('b'))->not->toBeEmpty();
});

it('still reads a quoted value containing a comma in an in rule', function (): void {
    $validator = new Validator();
    $rules = ['a' => 'in:"a,b",c'];

    expect($validator->passes(['a' => 'a,b'], $rules))->toBeTrue()
        ->and($validator->passes(['a' => 'c'], $rules))->toBeTrue()
        ->and($validator->passes(['a' => 'a'], $rules))->toBeFalse();
});

it('still accepts an empty array of rules and rejects an empty string', function (): void {
    $validator = new Validator();

    expect($validator->passes(['a' => 'x'], ['a' => []]))->toBeTrue()
        ->and(fn () => $validator->passes(['a' => 'x'], ['a' => '']))
        ->toThrow(InvalidArgumentException::class, 'Invalid rules for the a field: Unknown validation rule: ');
});

it('accepts a regex rule containing a pipe in an array', function (): void {
    $validator = new Validator();
    $alone = ['a' => ['regex:/^(a|b)$/']];
    $withRequired = ['a' => ['required', 'regex:/^(a|b)$/']];

    expect($validator->passes(['a' => 'b'], $alone))->toBeTrue()
        ->and($validator->passes(['a' => 'c'], $alone))->toBeFalse()
        ->and($validator->passes(['a' => 'b'], $withRequired))->toBeTrue()
        ->and($validator->passes(['a' => 'c'], $withRequired))->toBeFalse()
        ->and($validator->passes(['a' => ''], $withRequired))->toBeFalse();
});
