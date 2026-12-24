<?php

declare(strict_types=1);

use Marko\Config\Exceptions\ConfigException;
use Marko\Config\Range;

it('holds both bounds when built with between', function (): void {
    $range = Range::between(1, 65535);

    expect($range->min)->toBe(1)
        ->and($range->max)->toBe(65535);
});

it('holds only a minimum when built with atLeast', function (): void {
    $range = Range::atLeast(0);

    expect($range->min)->toBe(0)
        ->and($range->max)->toBeNull();
});

it('holds only a maximum when built with atMost', function (): void {
    $range = Range::atMost(100);

    expect($range->min)->toBeNull()
        ->and($range->max)->toBe(100);
});

it('contains a value on either bound', function (): void {
    $range = Range::between(1, 10);

    expect($range->contains(1))->toBeTrue()
        ->and($range->contains(10))->toBeTrue()
        ->and(Range::atLeast(0.5)->contains(0.5))->toBeTrue()
        ->and(Range::atMost(2.5)->contains(2.5))->toBeTrue();
});

it('does not contain a value outside its bounds', function (): void {
    $range = Range::between(1, 10);

    expect($range->contains(0))->toBeFalse()
        ->and($range->contains(11))->toBeFalse()
        ->and(Range::atLeast(0.5)->contains(0.4))->toBeFalse()
        ->and(Range::atMost(2.5)->contains(2.6))->toBeFalse();
});

it('throws ConfigException when the minimum is greater than the maximum', function (): void {
    expect(fn () => Range::between(10, 1))
        ->toThrow(ConfigException::class, 'Range minimum 10 is greater than its maximum 1')
        ->and(Range::between(5, 5)->contains(5))->toBeTrue();
});
