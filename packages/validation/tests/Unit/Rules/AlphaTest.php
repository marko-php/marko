<?php

declare(strict_types=1);

use Marko\Validation\Rules\Alpha;
use Marko\Validation\Rules\AlphaNumeric;

it('rejects an alpha value with a trailing newline', function (): void {
    $rule = new Alpha();

    expect($rule->passes('name', "abc\n", []))->toBeFalse()
        ->and($rule->passes('name', 'abc', []))->toBeTrue();
});

it('rejects an alpha_num value with a trailing newline', function (): void {
    $rule = new AlphaNumeric();

    expect($rule->passes('code', "abc1\n", []))->toBeFalse()
        ->and($rule->passes('code', 'abc1', []))->toBeTrue();
});
