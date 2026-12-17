<?php

declare(strict_types=1);

use Marko\Testing\Exceptions\AssertionFailedException;
use Marko\Testing\Fake\FakeUuidGenerator;

it('returns queued UUIDs in order', function (): void {
    $generator = new FakeUuidGenerator([
        '11111111-1111-4111-8111-111111111111',
        '22222222-2222-4222-8222-222222222222',
    ]);

    expect($generator->generate())->toBe('11111111-1111-4111-8111-111111111111')
        ->and($generator->generate())->toBe('22222222-2222-4222-8222-222222222222');
});

it('throws when the queued UUIDs run out', function (): void {
    $generator = new FakeUuidGenerator(['11111111-1111-4111-8111-111111111111']);
    $generator->generate();

    $exception = null;

    try {
        $generator->generate();
    } catch (AssertionFailedException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(AssertionFailedException::class)
        ->and($exception->getMessage())->toContain('1 UUID')
        ->and($exception->getSuggestion())->toContain('FakeUuidGenerator');
});

it('throws at once when an empty list of UUIDs is queued', function (): void {
    expect(fn () => new FakeUuidGenerator([])->generate())
        ->toThrow(AssertionFailedException::class, '0 UUIDs');
});

it('returns a deterministic sequence of valid version 4 UUIDs when none are queued', function (): void {
    $first = new FakeUuidGenerator();
    $second = new FakeUuidGenerator();

    $firstSequence = array_map(fn (): string => $first->generate(), range(1, 12));
    $secondSequence = array_map(fn (): string => $second->generate(), range(1, 12));

    expect($firstSequence[0])->toBe('00000000-0000-4000-8000-000000000001')
        ->and($firstSequence[1])->toBe('00000000-0000-4000-8000-000000000002')
        ->and($firstSequence)->toBe($secondSequence)
        ->and($firstSequence)->each->toMatch(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
        );
});
