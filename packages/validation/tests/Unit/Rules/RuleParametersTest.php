<?php

declare(strict_types=1);

use Marko\Routing\Http\UploadedFile;
use Marko\Validation\Contracts\NumericAwareRuleInterface;
use Marko\Validation\Contracts\ParameterizedRuleInterface;
use Marko\Validation\Contracts\WildcardAwareRuleInterface;
use Marko\Validation\Rules\After;
use Marko\Validation\Rules\AfterOrEqual;
use Marko\Validation\Rules\Before;
use Marko\Validation\Rules\BeforeOrEqual;
use Marko\Validation\Rules\Between;
use Marko\Validation\Rules\Date;
use Marko\Validation\Rules\Different;
use Marko\Validation\Rules\Digits;
use Marko\Validation\Rules\DigitsBetween;
use Marko\Validation\Rules\Enum;
use Marko\Validation\Rules\In;
use Marko\Validation\Rules\Max;
use Marko\Validation\Rules\MaxSize;
use Marko\Validation\Rules\Mimes;
use Marko\Validation\Rules\MimeTypes;
use Marko\Validation\Rules\Min;
use Marko\Validation\Rules\MinSize;
use Marko\Validation\Rules\NotIn;
use Marko\Validation\Rules\Regex;
use Marko\Validation\Rules\RequiredIf;
use Marko\Validation\Rules\RequiredUnless;
use Marko\Validation\Rules\RequiredWith;
use Marko\Validation\Rules\RequiredWithout;
use Marko\Validation\Rules\Same;
use Marko\Validation\Rules\Size;
use Marko\Validation\Rules\Url;
use Marko\Validation\Rules\Uuid;
use Marko\Validation\Tests\Support\Enums\Status;
use Marko\Validation\Tests\Support\TestUploads;

it('exposes the parameters of each built-in rule under their documented names', function (
    ParameterizedRuleInterface $rule,
    array $parameters,
): void {
    expect($rule->parameters())->toBe($parameters);
})->with([
    'min' => [new Min(5), ['min' => 5]],
    'max' => [new Max(255.0), ['max' => 255.0]],
    'between' => [new Between(1, 10), ['min' => 1, 'max' => 10]],
    'size' => [new Size(3), ['size' => 3]],
    'digits' => [new Digits(4), ['digits' => 4]],
    'digits_between' => [new DigitsBetween(2, 5), ['min' => 2, 'max' => 5]],
    'min_size' => [new MinSize(10), ['min' => 10]],
    'max_size' => [new MaxSize(2048), ['max' => 2048]],
    'in' => [new In('draft', 'published'), ['values' => "'draft', 'published'"]],
    'not_in' => [new NotIn('admin', 'root'), ['values' => "'admin', 'root'"]],
    'enum' => [Enum::of(Status::class), ['values' => "'draft', 'published', 'archived'"]],
    'mimes' => [new Mimes('jpg', 'png'), ['extensions' => 'jpg, png']],
    'mimetypes' => [new MimeTypes('image/*', 'application/pdf'), ['types' => 'image/*, application/pdf']],
    'url' => [new Url('http', 'https', 'ftp'), ['schemes' => 'http, https, ftp']],
    'regex' => [new Regex('/^[a-z]+$/'), ['pattern' => '/^[a-z]+$/']],
    'date' => [new Date('Y-m-d'), ['format' => 'Y-m-d']],
    'uuid' => [new Uuid(4), ['version' => 4]],
    'same' => [new Same('password_confirmation'), ['other' => 'password_confirmation']],
    'different' => [new Different('old_email'), ['other' => 'old_email']],
    'required_if' => [new RequiredIf('type', 'video', 'audio'), ['other' => 'type', 'values' => 'video, audio']],
    'required_unless' => [new RequiredUnless('type', 'video'), ['other' => 'type', 'values' => 'video']],
    'required_with' => [new RequiredWith('phone', 'email'), ['other' => 'phone / email']],
    'required_without' => [new RequiredWithout('phone'), ['other' => 'phone']],
    'after' => [new After('2026-06-15'), ['date' => '2026-06-15']],
    'after_or_equal' => [new AfterOrEqual('start_date'), ['date' => 'start_date']],
    'before' => [new Before('today'), ['date' => 'today']],
    'before_or_equal' => [new BeforeOrEqual('2026-12-31'), ['date' => '2026-12-31']],
]);

it('exposes list parameters as the text of the default message', function (
    ParameterizedRuleInterface $rule,
    string $key,
    string|UploadedFile $value,
): void {
    expect($rule->message('field', $value))->toContain((string) $rule->parameters()[$key]);
})->with([
    'in' => [new In('draft', 'published'), 'values', 'x'],
    'not_in' => [new NotIn('admin', 'root'), 'values', 'x'],
    'enum' => [Enum::of(Status::class), 'values', 'x'],
    'mimes' => [new Mimes('jpeg', 'png'), 'extensions', TestUploads::png()],
    'mimetypes' => [new MimeTypes('image/*', 'application/pdf'), 'types', TestUploads::png()],
    'url' => [new Url('http', 'https'), 'schemes', 'x'],
    'required_if' => [new RequiredIf('type', 'video', 'audio'), 'values', 'x'],
    'required_with' => [new RequiredWith('phone', 'email'), 'other', 'x'],
]);

it('leaves out the format and version that were not given', function (
    ParameterizedRuleInterface $rule,
): void {
    expect($rule->parameters())->toBeEmpty();
})->with([
    'date' => [new Date()],
    'uuid' => [new Uuid()],
]);

it('exposes the concrete path after the wildcard indexes are filled', function (
    WildcardAwareRuleInterface $rule,
    array $parameters,
): void {
    $concrete = $rule->forWildcardIndexes('items.*.check', ['0']);

    expect($concrete)->toBeInstanceOf(ParameterizedRuleInterface::class)
        ->and($concrete->parameters())->toBe($parameters);
})->with([
    'same' => [new Same('items.*.sku'), ['other' => 'items.0.sku']],
    'different' => [new Different('items.*.sku'), ['other' => 'items.0.sku']],
    'required_if' => [
        new RequiredIf('items.*.type', 'video'),
        ['other' => 'items.0.type', 'values' => 'video'],
    ],
    'required_with' => [new RequiredWith('items.*.a', 'items.*.b'), ['other' => 'items.0.a / items.0.b']],
    'after' => [new After('items.*.starts_at'), ['date' => 'items.0.starts_at']],
]);

it('keeps the parameters of a size rule in numeric mode', function (
    NumericAwareRuleInterface $rule,
    array $parameters,
): void {
    $numeric = $rule->asNumeric();

    expect($numeric)->toBeInstanceOf(ParameterizedRuleInterface::class)
        ->and($numeric->parameters())->toBe($parameters);
})->with([
    'min' => [new Min(5), ['min' => 5]],
    'max' => [new Max(255.0), ['max' => 255.0]],
    'between' => [new Between(1, 10), ['min' => 1, 'max' => 10]],
    'size' => [new Size(3), ['size' => 3]],
]);

it('exposes only the cases an enum rule still allows', function (): void {
    $rule = Enum::of(Status::class);

    expect($rule->only(Status::Draft, Status::Published)->parameters())->toBe(['values' => "'draft', 'published'"])
        ->and($rule->except(Status::Draft)->parameters())->toBe(['values' => "'published', 'archived'"]);
});
