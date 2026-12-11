<?php

declare(strict_types=1);

use Marko\Validation\Contracts\RuleInterface;
use Marko\Validation\Rules\Email;

it('implements RuleInterface', function (): void {
    expect(new Email())->toBeInstanceOf(RuleInterface::class);
});

it('passes for valid email', function (): void {
    $rule = new Email();

    expect($rule->passes('email', 'test@example.com', []))->toBeTrue();
});

it('passes for email with subdomain', function (): void {
    $rule = new Email();

    expect($rule->passes('email', 'test@mail.example.com', []))->toBeTrue();
});

it('passes for email with plus sign', function (): void {
    $rule = new Email();

    expect($rule->passes('email', 'test+tag@example.com', []))->toBeTrue();
});

it('fails for invalid email', function (): void {
    $rule = new Email();

    expect($rule->passes('email', 'not-an-email', []))->toBeFalse();
});

it('fails for email without domain', function (): void {
    $rule = new Email();

    expect($rule->passes('email', 'test@', []))->toBeFalse();
});

it('fails for email without at sign', function (): void {
    $rule = new Email();

    expect($rule->passes('email', 'testexample.com', []))->toBeFalse();
});

it('passes for null value', function (): void {
    $rule = new Email();

    expect($rule->passes('email', null, []))->toBeTrue();
});

it('passes for empty string', function (): void {
    $rule = new Email();

    expect($rule->passes('email', '', []))->toBeTrue();
});

it('fails for non-string value', function (): void {
    $rule = new Email();

    expect($rule->passes('email', 123, []))->toBeFalse();
});

it('returns correct error message', function (): void {
    $rule = new Email();

    expect($rule->message('email', 'invalid'))->toBe('The email field must be a valid email address.');
});
