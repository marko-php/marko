<?php

declare(strict_types=1);

use Marko\Search\Value\FilterOperator;
use Marko\Search\Value\SearchFilter;

it('defines SearchFilter value object with field, operator, and value', function (): void {
    $filter = new SearchFilter(
        'status',
        FilterOperator::Equals,
        'active',
    );

    expect($filter->field)->toBe('status')
        ->and($filter->operator)->toBe(FilterOperator::Equals)
        ->and($filter->value)->toBe('active');
});

it('defines FilterOperator enum with all expected cases', function (): void {
    expect(FilterOperator::Equals->value)->toBe('equals')
        ->and(FilterOperator::NotEquals->value)->toBe('not_equals')
        ->and(FilterOperator::GreaterThan->value)->toBe('greater_than')
        ->and(FilterOperator::LessThan->value)->toBe('less_than')
        ->and(FilterOperator::In->value)->toBe('in')
        ->and(FilterOperator::Like->value)->toBe('like');
});

it('supports mixed value types in SearchFilter', function (): void {
    $stringFilter = new SearchFilter('name', FilterOperator::Like, 'foo%');
    $intFilter = new SearchFilter('age', FilterOperator::GreaterThan, 18);
    $arrayFilter = new SearchFilter('status', FilterOperator::In, ['active', 'pending']);

    expect($stringFilter->value)->toBe('foo%')
        ->and($intFilter->value)->toBe(18)
        ->and($arrayFilter->value)->toBe(['active', 'pending']);
});
