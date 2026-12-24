<?php

declare(strict_types=1);

use Marko\Search\Value\SearchResult;

it('defines SearchResult value object with items, total, and query metadata', function (): void {
    $result = new SearchResult(
        ['item1', 'item2'],
        100,
        'hello',
        1,
        15,
    );

    expect($result->items)->toBe(['item1', 'item2'])
        ->and($result->total)->toBe(100)
        ->and($result->query)->toBe('hello')
        ->and($result->page)->toBe(1)
        ->and($result->perPage)->toBe(15);
});

it('calculates total pages correctly', function (): void {
    $result = new SearchResult(
        [],
        100,
        'test',
        1,
        15,
    );

    expect($result->totalPages())->toBe(7);
});

it('returns true for isEmpty when no items', function (): void {
    $result = new SearchResult(
        [],
        0,
        'test',
        1,
        15,
    );

    expect($result->isEmpty())->toBeTrue();
});

it('returns false for isEmpty when has items', function (): void {
    $result = new SearchResult(
        ['item'],
        1,
        'test',
        1,
        15,
    );

    expect($result->isEmpty())->toBeFalse();
});
