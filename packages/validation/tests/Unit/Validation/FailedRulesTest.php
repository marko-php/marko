<?php

declare(strict_types=1);

use Marko\Routing\Http\ExceptionRenderer;
use Marko\Routing\Http\Request;
use Marko\Validation\Contracts\RuleInterface;
use Marko\Validation\Exceptions\ValidationException;
use Marko\Validation\Rules\Email;
use Marko\Validation\Rules\Enum;
use Marko\Validation\Rules\Exists;
use Marko\Validation\Rules\Unique;
use Marko\Validation\Tests\Support\Rules\AlwaysFailingRule;
use Marko\Validation\Tests\Support\Rules\ExtendedEmailRule;
use Marko\Validation\Tests\Support\Rules\TwoMessageRule;
use Marko\Validation\Tests\Support\Rules\WildcardRebindingRule;
use Marko\Validation\Validation\RuleName;
use Marko\Validation\Validation\RuleParser;
use Marko\Validation\Validation\ValidationErrors;
use Marko\Validation\Validation\Validator;

it('returns the short name of a failed string rule', function (): void {
    $errors = new Validator()->validate([], ['email' => 'required']);

    expect($errors->failedRules('email'))->toBe(['required']);
});

it('returns the short name of a failed built-in rule object', function (): void {
    $errors = new Validator()->validate(['email' => 'nope'], ['email' => [new Email()]]);

    expect($errors->failedRules('email'))->toBe(['email']);
});

it('names the rule built from each rule string after that string', function (string $ruleString): void {
    $rule = new RuleParser()->parse($ruleString)[0];

    expect(RuleName::of($rule))->toBe(explode(':', $ruleString)[0]);
})->with([
    'required',
    'email',
    'url',
    'numeric',
    'integer',
    'string',
    'array',
    'boolean',
    'alpha',
    'alpha_num',
    'confirmed',
    'nullable',
    'sometimes',
    'present',
    'prohibited',
    'accepted',
    'declined',
    'required_if:other,yes',
    'required_unless:other,yes',
    'required_with:other',
    'required_without:other',
    'min:1',
    'max:1',
    'between:1,2',
    'in:a,b',
    'not_in:a,b',
    'same:other',
    'different:other',
    'regex:/^a$/',
    'date',
    'file',
    'image',
    'mimes:jpg',
    'mimetypes:image/png',
    'max_size:10',
    'min_size:10',
    'uuid',
    'ulid',
    'json',
    'list',
    'digits:4',
    'digits_between:4,6',
    'size:1',
    'after:2020-01-01',
    'after_or_equal:2020-01-01',
    'before:2020-01-01',
    'before_or_equal:2020-01-01',
    'distinct',
]);

it('reports the bool alias as boolean', function (): void {
    $errors = new Validator()->validate(['active' => 'maybe'], ['active' => 'bool']);

    expect(RuleName::of(new RuleParser()->parse('bool')[0]))->toBe('boolean')
        ->and($errors->failedRules('active'))->toBe(['boolean']);
});

it('returns the class name of a failed custom rule', function (): void {
    $errors = new Validator()->validate(['code' => 'x'], ['code' => [new AlwaysFailingRule()]]);

    expect($errors->failedRules('code'))->toBe([AlwaysFailingRule::class]);
});

it('returns the class name of a custom rule that extends a built-in rule', function (): void {
    $errors = new Validator()->validate(['email' => 'nope'], ['email' => [new ExtendedEmailRule()]]);

    expect($errors->failedRules('email'))->toBe([ExtendedEmailRule::class]);
});

it('has a unique short name for every built-in rule', function (): void {
    $names = [];

    foreach (glob(__DIR__ . '/../../../src/Rules/*.php') as $file) {
        $class = 'Marko\\Validation\\Rules\\' . basename($file, '.php');
        $reflection = new ReflectionClass($class);

        if (
            $reflection->isAbstract()
            || !$reflection->implementsInterface(RuleInterface::class)
        ) {
            continue;
        }

        $names[$class] = RuleName::of($reflection->newInstanceWithoutConstructor());
    }

    $malformed = array_filter($names, static fn (string $name): bool => preg_match('/^[a-z_]+$/', $name) !== 1);

    expect($names)->not->toBeEmpty()
        ->and($malformed)->toBeEmpty()
        ->and(count(array_unique($names)))->toBe(count($names))
        ->and($names[Enum::class])->toBe('enum')
        ->and($names[Exists::class])->toBe('exists')
        ->and($names[Unique::class])->toBe('unique');
});

it('lists every failed rule of a field in the order they failed', function (): void {
    $errors = new Validator()->validate(['age' => 'x'], ['age' => 'email|min:5|numeric']);

    expect($errors->failedRules('age'))->toBe(['email', 'min', 'numeric']);
});

it('lists a multi-message rule once', function (): void {
    $errors = new Validator()->validate(['password' => 'abc'], ['password' => [new TwoMessageRule()]]);

    expect($errors->get('password'))->toHaveCount(2)
        ->and($errors->failedRules('password'))->toBe([TwoMessageRule::class]);
});

it('keys failed rules by the concrete field of a wildcard key', function (): void {
    $errors = new Validator()->validate(
        ['items' => [['name' => ''], ['name' => 'ok'], []]],
        ['items.*.name' => 'required'],
    );

    expect($errors->failedRules('items.0.name'))->toBe(['required'])
        ->and($errors->failedRules('items.1.name'))->toBeEmpty()
        ->and($errors->failedRules('items.2.name'))->toBe(['required'])
        ->and($errors->failedRules('items.*.name'))->toBeEmpty();
});

it('names a wildcard-aware rule after the parsed rule when the bound rule has another class', function (): void {
    $errors = new Validator()->validate(['items' => ['a']], ['items.*' => [new WildcardRebindingRule()]]);

    expect($errors->failedRules('items.0'))->toBe([WildcardRebindingRule::class]);
});

it('returns no failed rules for a field without errors', function (): void {
    $errors = new Validator()->validate(['name' => 'Ada'], ['name' => 'required', 'email' => 'required']);

    expect($errors->failedRules('name'))->toBeEmpty()
        ->and($errors->failedRules('unknown'))->toBeEmpty();
});

it('returns no failed rules for an error that came from no rule', function (): void {
    $errors = new Validator()->validate(['items' => 'x'], ['items.*' => 'required']);

    expect($errors->has('items'))->toBeTrue()
        ->and($errors->failedRules('items'))->toBeEmpty();
});

it('returns no failed rules for errors rebuilt from an array', function (): void {
    $errors = new ValidationErrors(['email' => ['The email field is required.']]);

    expect($errors->has('email'))->toBeTrue()
        ->and($errors->failedRules('email'))->toBeEmpty();
});

it('leaves the 422 response body unchanged when errors carry rule names', function (): void {
    $errors = new Validator()->validate([], ['email' => 'required']);

    $response = new ExceptionRenderer()->render(
        ValidationException::withErrors($errors),
        new Request(server: ['HTTP_ACCEPT' => 'application/json']),
    );

    expect($errors->failedRules('email'))->toBe(['required'])
        ->and(json_decode($response->body(), true))->toBe([
            'message' => 'The given data was invalid.',
            'errors' => ['email' => ['The email field is required.']],
        ]);
});
