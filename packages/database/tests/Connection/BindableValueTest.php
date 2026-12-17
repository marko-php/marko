<?php

declare(strict_types=1);

use Marko\Database\Connection\BindableValue;

enum BindableValueTestStatus: string
{
    case Active = 'active';
}

describe('BindableValue', function (): void {
    it('accepts scalars, null and arrays', function (): void {
        expect(BindableValue::accepts('a'))->toBeTrue()
            ->and(BindableValue::accepts(1))->toBeTrue()
            ->and(BindableValue::accepts(1.5))->toBeTrue()
            ->and(BindableValue::accepts(true))->toBeTrue()
            ->and(BindableValue::accepts(null))->toBeTrue()
            ->and(BindableValue::accepts(['a']))->toBeTrue();
    });

    it('accepts a Stringable object', function (): void {
        $label = new class () implements Stringable
        {
            public function __toString(): string
            {
                return 'label';
            }
        };

        expect(BindableValue::accepts($label))->toBeTrue();
    });

    it('accepts a GMP number', function (): void {
        expect(BindableValue::accepts(gmp_init('123456789012345678901234567890')))->toBeTrue();
    })->skip(!extension_loaded('gmp'), 'ext-gmp is not installed');

    it('refuses an object PHP cannot cast to string', function (): void {
        expect(BindableValue::accepts(new DateTimeImmutable('2026-12-17 10:00:00')))->toBeFalse()
            ->and(BindableValue::accepts(BindableValueTestStatus::Active))->toBeFalse()
            ->and(BindableValue::accepts(new stdClass()))->toBeFalse();
    });
});
