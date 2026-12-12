<?php

declare(strict_types=1);

use Marko\Validation\Exceptions\ValidationException;
use Marko\Validation\Rules\Required;
use Marko\Validation\Tests\Support\Rules\AlwaysFailingRule;
use Marko\Validation\Tests\Support\Rules\FieldParameterRule;
use Marko\Validation\Tests\Support\Rules\IndexBindingRule;
use Marko\Validation\Tests\Support\Rules\RecordingRule;
use Marko\Validation\Tests\Support\Rules\UnreadMessagesRule;
use Marko\Validation\Validation\Validator;

/**
 * The message of the InvalidArgumentException that validate() throws for these messages,
 * or an empty string when it throws none.
 */
function customMessagesFailure(
    array $data,
    array $rules,
    array $messages,
): string {
    try {
        new Validator()->validate($data, $rules, $messages);
    } catch (InvalidArgumentException $exception) {
        return $exception->getMessage();
    }

    return '';
}

it('replaces the default message with the message for a field and rule', function (): void {
    $errors = new Validator()->validate(
        [],
        ['email' => ['required']],
        ['email' => ['required' => 'We need your email.']],
    );

    expect($errors->get('email'))->toBe(['We need your email.']);
});

it('applies a top-level rule message to every field', function (): void {
    $errors = new Validator()->validate(
        [],
        ['email' => ['required'], 'name' => ['required']],
        ['required' => 'Please fill this in.'],
    );

    expect($errors->get('email'))->toBe(['Please fill this in.'])
        ->and($errors->get('name'))->toBe(['Please fill this in.']);
});

it('prefers the message for a field and rule over the top-level rule message', function (): void {
    $errors = new Validator()->validate(
        [],
        ['email' => ['required'], 'name' => ['required']],
        [
            'required' => 'Please fill this in.',
            'email' => ['required' => 'We need your email.'],
        ],
    );

    expect($errors->get('email'))->toBe(['We need your email.'])
        ->and($errors->get('name'))->toBe(['Please fill this in.']);
});

it('applies the same message to a string rule and a rule object', function (): void {
    $errors = new Validator()->validate(
        [],
        ['email' => ['required'], 'name' => [new Required()]],
        ['required' => 'Please fill this in.'],
    );

    expect($errors->get('email'))->toBe(['Please fill this in.'])
        ->and($errors->get('name'))->toBe(['Please fill this in.']);
});

it('applies a message keyed by the class name of a custom rule', function (): void {
    $errors = new Validator()->validate(
        ['slug' => 'x'],
        ['slug' => [new AlwaysFailingRule()]],
        ['slug' => [AlwaysFailingRule::class => 'Use lowercase letters.']],
    );

    expect($errors->get('slug'))->toBe(['Use lowercase letters.'])
        ->and($errors->failedRules('slug'))->toBe([AlwaysFailingRule::class]);
});

it('keeps the default message of rules without a custom message', function (): void {
    $errors = new Validator()->validate(
        [],
        ['email' => ['required'], 'name' => ['required']],
        ['email' => ['required' => 'We need your email.']],
    );

    expect($errors->get('email'))->toBe(['We need your email.'])
        ->and($errors->get('name'))->toBe(['The name field is required.']);
});

it('adds the custom message of a multi-message rule once', function (): void {
    $errors = new Validator()->validate(
        ['pin' => 'x'],
        ['pin' => [new UnreadMessagesRule()]],
        ['pin' => [UnreadMessagesRule::class => 'The pin is not strong enough.']],
    );

    expect($errors->get('pin'))->toBe(['The pin is not strong enough.']);
});

it('applies a message keyed by a wildcard field to every matched field', function (): void {
    $errors = new Validator()->validate(
        ['items' => [['name' => ''], ['name' => 'ok'], ['name' => '']]],
        ['items.*.name' => ['required']],
        ['items.*.name' => ['required' => 'Every item needs a name.']],
    );

    expect($errors->get('items.0.name'))->toBe(['Every item needs a name.'])
        ->and($errors->has('items.1.name'))->toBeFalse()
        ->and($errors->get('items.2.name'))->toBe(['Every item needs a name.']);
});

it('accepts messages for a field that has the same name as a rule', function (): void {
    $rules = ['email' => ['required', 'email']];
    $messages = ['email' => ['required' => 'We need your email.', 'email' => 'That is not an email.']];

    $missing = new Validator()->validate([], $rules, $messages);
    $invalid = new Validator()->validate(['email' => 'nope'], $rules, $messages);

    expect($missing->get('email'))->toBe(['We need your email.'])
        ->and($invalid->get('email'))->toBe(['That is not an email.']);
});

it('accepts messages for a numeric field key', function (): void {
    $errors = new Validator()->validate(
        [],
        ['404' => ['required']],
        ['404' => ['required' => 'The code is missing.']],
    );

    expect($errors->get('404'))->toBe(['The code is missing.']);
});

it('replaces the field and the parameters of the rule in a message', function (): void {
    $errors = new Validator()->validate(
        ['name' => 'abcdefgh'],
        ['name' => ['max:5']],
        ['max' => 'Shorten :field to :max characters.'],
    );

    expect($errors->get('name'))->toBe(['Shorten name to 5 characters.']);
});

it('replaces placeholders with the concrete field and path of a wildcard key', function (): void {
    $errors = new Validator()->validate(
        ['items' => [['sku' => 'a', 'check' => 'a'], ['sku' => 'b', 'check' => 'x']]],
        ['items.*.check' => ['same:items.*.sku']],
        ['same' => ':field must match :other.'],
    );

    expect($errors->all())->toBe(['items.1.check' => ['items.1.check must match items.1.sku.']]);
});

it('does not replace placeholders inside a replaced value', function (): void {
    $errors = new Validator()->validate(
        ['items' => [':max' => ['qty' => 9]]],
        ['items.*.qty' => ['max:5']],
        ['max' => ':field allows :max.'],
    );

    expect($errors->get('items.:max.qty'))->toBe(['items.:max.qty allows 5.']);
});

it('leaves a colon that directly follows a letter or digit as plain text', function (): void {
    $errors = new Validator()->validate(
        [],
        ['start' => ['required']],
        ['required' => 'Use Time:field or 2:field, not :field.'],
    );

    expect($errors->get('start'))->toBe(['Use Time:field or 2:field, not start.']);
});

it('throws for a message keyed by a field without rules', function (): void {
    $message = customMessagesFailure(
        ['email' => 'a@example.com'],
        ['email' => ['required'], 'name' => ['required']],
        ['emial' => ['required' => 'We need your email.']],
    );

    expect($message)
        ->toContain('emial')
        ->toContain('email, name');
});

it('throws for a message keyed by a rule the field does not have', function (): void {
    $message = customMessagesFailure(
        ['email' => 'a@example.com'],
        ['email' => ['required', 'email']],
        ['email' => ['max' => 'Too long.']],
    );

    expect($message)
        ->toContain('"email"')
        ->toContain('"max"')
        ->toContain('required, email');
});

it('throws for a top-level message that matches no rule', function (): void {
    $message = customMessagesFailure(
        ['email' => 'a@example.com'],
        ['email' => ['required', 'email'], 'name' => ['required']],
        ['reqired' => 'Please fill this in.'],
    );

    expect($message)
        ->toContain('"reqired"')
        ->toContain('required, email');
});

it('throws for a message keyed by field.rule', function (): void {
    $message = customMessagesFailure(
        [],
        ['email' => ['required']],
        ['email.required' => 'We need your email.'],
    );

    expect($message)
        ->toContain('"email.required"')
        ->toContain('Rules in use: required')
        ->toContain("['email' => ['required' => '...']]");
});

it('throws for a message that is not text', function (): void {
    $rules = ['email' => ['required']];

    $topLevel = customMessagesFailure([], $rules, ['required' => 5]);
    $nested = customMessagesFailure([], $rules, ['email' => ['required' => ['We need it.']]]);
    $missing = customMessagesFailure([], $rules, ['email' => ['required' => null]]);
    $numericRule = customMessagesFailure([], $rules, ['email' => ['Some text']]);
    $numericNotText = customMessagesFailure([], $rules, ['email' => [5]]);
    $numericTopLevel = customMessagesFailure([], $rules, [5]);

    expect($topLevel)
        ->toContain('"required"')
        ->toContain('int')
        ->and($nested)
        ->toContain('"required"')
        ->toContain('array')
        ->and($missing)
        ->toContain('"required"')
        ->toContain('null')
        ->and($numericRule)
        ->toContain('"0"')
        ->toContain('"email"')
        ->toContain('required')
        ->and($numericNotText)
        ->toContain('"0"')
        ->toContain('int')
        ->and($numericTopLevel)
        ->toContain('"0"')
        ->toContain('int');
});

it('throws for an unknown placeholder', function (): void {
    $message = customMessagesFailure(
        ['name' => 'abcdefgh'],
        ['name' => ['max:5']],
        ['max' => 'At most :maximum characters.'],
    );

    expect($message)
        ->toContain(':maximum')
        ->toContain('"max"')
        ->toContain('"name"')
        ->toContain(':field, :max');
});

it('checks the placeholders against every rule with the same name', function (): void {
    $data = ['id' => '6ba7b810-9dad-11d1-80b4-00c04fd430c8'];
    $messages = ['uuid' => 'The id must be a version :version UUID.'];

    $plainFirst = customMessagesFailure($data, ['id' => ['uuid', 'uuid:4']], $messages);
    $versionFirst = customMessagesFailure($data, ['id' => ['uuid:4', 'uuid']], $messages);

    expect($plainFirst)
        ->toContain(':version')
        ->toContain('"uuid"')
        ->and($versionFirst)
        ->toContain(':version')
        ->toContain('"uuid"');
});

it('throws for a parameter placeholder on a custom rule without parameters', function (): void {
    $message = customMessagesFailure(
        ['slug' => 'x'],
        ['slug' => [new AlwaysFailingRule()]],
        ['slug' => [AlwaysFailingRule::class => 'At most :max characters.']],
    );

    expect($message)
        ->toContain(':max')
        ->toContain(AlwaysFailingRule::class)
        ->toContain('Placeholders of the rule: :field.');
});

it('throws for a rule that exposes a parameter named field', function (): void {
    $rules = ['slug' => [new FieldParameterRule()], 'name' => ['required']];

    $message = customMessagesFailure(
        ['slug' => 'x'],
        $rules,
        ['slug' => [FieldParameterRule::class => 'The :field is wrong.']],
    );
    $withoutMessage = customMessagesFailure(
        ['slug' => 'x'],
        $rules,
        ['required' => 'Please fill this in.'],
    );

    expect($message)
        ->toContain('"field"')
        ->toContain('reserved')
        ->toContain(FieldParameterRule::class)
        ->and($withoutMessage)
        ->toBeEmpty();
});

it(
    'throws for an invalid message key or placeholder when the data is valid',
    function (array $messages, string $expected): void {
        $recorder = new RecordingRule();

        $message = customMessagesFailure(
            ['name' => 'abc', 'code' => 'ab'],
            ['name' => [$recorder], 'code' => ['max:5']],
            $messages,
        );

        expect($message)
            ->toContain($expected)
            ->and($recorder->calls)
            ->toBe(0);
    },
)->with([
    'a field without rules' => [['nmae' => ['required' => 'x']], '"nmae"'],
    'a rule the field does not have' => [['code' => ['min' => 'x']], '"min"'],
    'a rule no field uses' => [['reqired' => 'x'], '"reqired"'],
    'an unknown placeholder' => [['max' => 'At most :maximum.'], ':maximum'],
]);

it(
    'throws for an invalid message when a wildcard key matches no rows',
    function (array $messages, string $expected): void {
        $message = customMessagesFailure(
            ['items' => []],
            ['items.*.name' => ['required']],
            $messages,
        );

        expect($message)->toContain($expected);
    },
)->with([
    'a rule the field does not have' => [['items.*.name' => ['max' => 'x']], '"max"'],
    'an unknown placeholder' => [['items.*.name' => ['required' => 'Fill in :nope.']], ':nope'],
]);

it('reports invalid rules of a later field before it checks any data', function (): void {
    $recorder = new RecordingRule();
    $validator = new Validator();

    expect(fn () => $validator->validate(
        ['name' => 'abc', 'code' => 'ab'],
        ['name' => [$recorder], 'code' => ['nosuchrule']],
    ))->toThrow(InvalidArgumentException::class, 'Invalid rules for the code field: ')
        ->and($recorder->calls)->toBe(0);
});

it('passes custom messages through validateOrFail, passes and fails', function (): void {
    $validator = new Validator();
    $rules = ['email' => ['required']];
    $messages = ['email' => ['required' => 'We need your email.']];
    $invalidMessages = ['emial' => ['required' => 'We need your email.']];

    try {
        $validator->validateOrFail([], $rules, $messages);
        $errors = null;
    } catch (ValidationException $exception) {
        $errors = $exception->errors();
    }

    expect($errors?->get('email'))->toBe(['We need your email.'])
        ->and(fn () => $validator->validateOrFail(['email' => 'a@example.com'], $rules, $invalidMessages))
        ->toThrow(InvalidArgumentException::class, '"emial"')
        ->and(fn () => $validator->passes(['email' => 'a@example.com'], $rules, $invalidMessages))
        ->toThrow(InvalidArgumentException::class, '"emial"')
        ->and(fn () => $validator->fails(['email' => 'a@example.com'], $rules, $invalidMessages))
        ->toThrow(InvalidArgumentException::class, '"emial"');
});

it('reads the placeholders from the rule bound to the wildcard indexes', function (): void {
    $rules = ['items.*.name' => [new IndexBindingRule()]];
    $messages = ['items.*.name' => [IndexBindingRule::class => 'Row :first is wrong.']];

    $withoutRows = customMessagesFailure(['items' => []], $rules, $messages);
    $errors = new Validator()->validate(['items' => ['a' => ['name' => 'x']]], $rules, $messages);

    expect($withoutRows)
        ->toBeEmpty()
        ->and($errors->get('items.a.name'))
        ->toBe(['Row a is wrong.']);
});
