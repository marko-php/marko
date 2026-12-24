<?php

declare(strict_types=1);

use Marko\Core\Attributes\Hidden;
use Marko\Core\Support\HiddenProperties;
use Marko\Core\Support\JsonEncoder;
use Marko\Pagination\Contracts\PaginatorInterface;
use Marko\Pagination\Exceptions\PaginationException;
use Marko\Pagination\OffsetPaginator;

readonly class HiddenOffsetItem implements JsonSerializable
{
    public function __construct(
        public string $name,
        #[Hidden] public string $password,
    ) {}

    public function jsonSerialize(): object
    {
        return HiddenProperties::omit($this);
    }
}

it('implements PaginatorInterface', function () {
    $paginator = new OffsetPaginator(
        ['a', 'b', 'c'],
        50,
        15,
        1,
    );

    expect($paginator)->toBeInstanceOf(PaginatorInterface::class);
});

it('creates OffsetPaginator with items, total, perPage, and currentPage', function () {
    $items = ['a', 'b', 'c'];
    $paginator = new OffsetPaginator(
        $items,
        50,
        15,
        2,
    );

    expect($paginator->items())->toBe($items)
        ->and($paginator->total())->toBe(50)
        ->and($paginator->perPage())->toBe(15)
        ->and($paginator->currentPage())->toBe(2);
});

it('calculates lastPage from total and perPage', function () {
    $paginator = new OffsetPaginator(
        [],
        150,
        15,
        1,
    );

    expect($paginator->lastPage())->toBe(10);
});

it('calculates lastPage with ceiling for non-even division', function () {
    $paginator = new OffsetPaginator(
        [],
        151,
        15,
        1,
    );

    expect($paginator->lastPage())->toBe(11);
});

it('returns hasMorePages true when currentPage is less than lastPage', function () {
    $paginator = new OffsetPaginator(
        ['a'],
        30,
        10,
        2,
    );

    expect($paginator->hasMorePages())->toBeTrue();
});

it('returns hasMorePages false when on lastPage', function () {
    $paginator = new OffsetPaginator(
        ['a'],
        30,
        10,
        3,
    );

    expect($paginator->hasMorePages())->toBeFalse();
});

it('returns previousPage as null on first page', function () {
    $paginator = new OffsetPaginator(
        ['a'],
        30,
        10,
        1,
    );

    expect($paginator->previousPage())->toBeNull();
});

it('returns previousPage as currentPage minus 1', function () {
    $paginator = new OffsetPaginator(
        ['a'],
        30,
        10,
        3,
    );

    expect($paginator->previousPage())->toBe(2);
});

it('returns nextPage as null on last page', function () {
    $paginator = new OffsetPaginator(
        ['a'],
        30,
        10,
        3,
    );

    expect($paginator->nextPage())->toBeNull();
});

it('returns nextPage as currentPage plus 1', function () {
    $paginator = new OffsetPaginator(
        ['a'],
        30,
        10,
        1,
    );

    expect($paginator->nextPage())->toBe(2);
});

it('handles empty result set with zero total', function () {
    $paginator = new OffsetPaginator(
        [],
        0,
        15,
        1,
    );

    expect($paginator->lastPage())->toBe(1)
        ->and($paginator->hasMorePages())->toBeFalse()
        ->and($paginator->previousPage())->toBeNull()
        ->and($paginator->nextPage())->toBeNull()
        ->and($paginator->items())->toBe([]);
});

it('handles single-page result where total equals perPage', function () {
    $paginator = new OffsetPaginator(
        range(1, 15),
        15,
        15,
        1,
    );

    expect($paginator->lastPage())->toBe(1)
        ->and($paginator->hasMorePages())->toBeFalse()
        ->and($paginator->previousPage())->toBeNull()
        ->and($paginator->nextPage())->toBeNull();
});

it('handles single item result', function () {
    $paginator = new OffsetPaginator(
        ['only'],
        1,
        15,
        1,
    );

    expect($paginator->lastPage())->toBe(1)
        ->and($paginator->hasMorePages())->toBeFalse();
});

it('throws PaginationException for zero page number', function () {
    new OffsetPaginator(
        [],
        10,
        5,
        0,
    );
})->throws(PaginationException::class);

it('throws PaginationException for negative page number', function () {
    new OffsetPaginator(
        [],
        10,
        5,
        -1,
    );
})->throws(PaginationException::class);

it('throws PaginationException for zero perPage', function () {
    new OffsetPaginator(
        [],
        10,
        0,
        1,
    );
})->throws(PaginationException::class);

it('throws PaginationException for negative perPage', function () {
    new OffsetPaginator(
        [],
        10,
        -5,
        1,
    );
})->throws(PaginationException::class);

it('encodes an offset paginator as its toArray form', function () {
    $paginator = new OffsetPaginator(
        ['a', 'b'],
        5,
        2,
        1,
    );
    $expected = '{"items":["a","b"],"meta":{"total":5,"per_page":2,"current_page":1,"last_page":3},"links":{"previous":null,"next":2}}';

    expect(json_encode($paginator, JSON_THROW_ON_ERROR))->toBe($expected)
        ->and(JsonEncoder::encode($paginator))->toBe($expected);
});

it('encodes a paginator subclass with its own toArray form', function () {
    $paginator = new class (['a'], 1, 1, 1) extends OffsetPaginator
    {
        public function toArray(): array
        {
            return ['rows' => $this->items(), 'page' => $this->currentPage()];
        }
    };
    $expected = '{"rows":["a"],"page":1}';

    expect(json_encode($paginator, JSON_THROW_ON_ERROR))->toBe($expected)
        ->and(JsonEncoder::encode($paginator))->toBe($expected);
});

it('leaves a hidden property out of the items of a paginator', function () {
    $paginator = new OffsetPaginator(
        [new HiddenOffsetItem('Alice', 'secret')],
        1,
        1,
        1,
    );
    $expected = '{"items":[{"name":"Alice"}],"meta":{"total":1,"per_page":1,"current_page":1,"last_page":1},'
        . '"links":{"previous":null,"next":null}}';

    expect(json_encode($paginator, JSON_THROW_ON_ERROR))->toBe($expected)
        ->and(JsonEncoder::encode($paginator))->toBe($expected);
});
