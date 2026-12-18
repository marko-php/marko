<?php

declare(strict_types=1);

use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Core\Support\JsonEncoder;
use Marko\Pagination\Contracts\CursorInterface;
use Marko\Pagination\Cursor;
use Marko\Pagination\Exceptions\InvalidCursorException;
use Marko\Pagination\Exceptions\PaginationException;

it('implements CursorInterface', function () {
    $cursor = new Cursor(['id' => 42]);

    expect($cursor)->toBeInstanceOf(CursorInterface::class);
});

it('creates Cursor value object from column/value parameters', function () {
    $cursor = new Cursor(['id' => 42, 'created_at' => '2024-01-01']);

    expect($cursor->parameters())->toBe(['id' => 42, 'created_at' => '2024-01-01']);
});

it('retrieves individual parameter by name', function () {
    $cursor = new Cursor(['id' => 42, 'name' => 'test']);

    expect($cursor->parameter('id'))->toBe(42)
        ->and($cursor->parameter('name'))->toBe('test');
});

it('returns null for non-existent parameter', function () {
    $cursor = new Cursor(['id' => 42]);

    expect($cursor->parameter('missing'))->toBeNull();
});

it('encodes Cursor to URL-safe base64 string', function () {
    $cursor = new Cursor(['id' => 42]);

    $encoded = $cursor->encode();

    expect($encoded)->toBeString()
        ->and(base64_decode($encoded, true))->not->toBeFalse()
        ->and(json_decode(base64_decode($encoded), true))->toBe(['id' => 42]);
});

it('decodes base64 string back to Cursor', function () {
    $original = new Cursor(['id' => 42, 'created_at' => '2024-01-01']);
    $encoded = $original->encode();

    $decoded = Cursor::decode($encoded);

    expect($decoded)->toBeInstanceOf(Cursor::class)
        ->and($decoded->parameters())->toBe(['id' => 42, 'created_at' => '2024-01-01']);
});

it('roundtrips encode and decode correctly', function () {
    $params = ['id' => 100, 'sort' => 'desc', 'score' => 3.14];
    $cursor = new Cursor($params);

    $decoded = Cursor::decode($cursor->encode());

    expect($decoded->parameters())->toBe($params);
});

it('throws PaginationException for invalid base64 cursor string', function () {
    Cursor::decode('not-valid-base64!!!');
})->throws(PaginationException::class);

it('throws PaginationException for base64 string with invalid JSON', function () {
    $invalidJson = base64_encode('not json');

    Cursor::decode($invalidJson);
})->throws(PaginationException::class);

it('throws PaginationException for base64 string with non-array JSON', function () {
    $nonArrayJson = base64_encode('"just a string"');

    Cursor::decode($nonArrayJson);
})->throws(PaginationException::class);

it('throws PaginationException for empty cursor string', function () {
    Cursor::decode('');
})->throws(PaginationException::class);

it(
    'throws a 400 HTTP exception that is still a PaginationException for a malformed cursor',
    function (string $cursor) {
        try {
            Cursor::decode($cursor);
        } catch (PaginationException $exception) {
            expect($exception)->toBeInstanceOf(InvalidCursorException::class)
                ->toBeInstanceOf(HttpExceptionInterface::class)
                ->and($exception->getStatusCode())->toBe(400);

            return;
        }

        $this->fail('Cursor::decode() did not throw for a malformed cursor.');
    },
)->with([
    'empty' => [''],
    'whitespace' => ['eyJpZCI6 MTJ9'],
    'not base64' => ['not-valid-base64!!!'],
    'not JSON' => [base64_encode('not json')],
    'JSON that is not an array' => [base64_encode('"just a string"')],
]);

it('decodes a cursor after a round trip through a query string', function () {
    $params = ['title' => 'a>~?1'];

    $encoded = (new Cursor($params))->encode();
    parse_str("cursor=$encoded", $query);

    expect(Cursor::decode($query['cursor'])->parameters())->toBe($params);
});

it('encodes a cursor with URL-safe characters only', function (array $params) {
    expect(base64_encode(json_encode($params)))->toMatch('/[+\/=]/')
        ->and((new Cursor($params))->encode())->toMatch('/^[A-Za-z0-9_-]+$/');
})->with([
    'plus and padding' => [['title' => 'a>~?1']],
    'slash and padding' => [['title' => 'a?']],
    'double padding' => [['id' => 123]],
]);

it('throws for a cursor containing a space', function (string $cursor) {
    expect(fn () => Cursor::decode($cursor))->toThrow(PaginationException::class);
})->with([
    'space inside' => ['eyJpZCI6 MTJ9'],
    'space at the end' => ['eyJpZCI6MTJ9 '],
    'tab' => ["eyJpZCI6\tMTJ9"],
    'newline' => ["eyJpZCI6\nMTJ9"],
    'carriage return' => ["eyJpZCI6\rMTJ9"],
    'old cursor whose plus became a space' => ['eyJ0aXRsZSI6ImE fj8xIn0='],
]);

it('decodes a cursor created in the old standard base64 format', function (string $cursor, array $params) {
    expect(Cursor::decode($cursor)->parameters())->toBe($params);
})->with([
    'plus' => ['eyJ0aXRsZSI6ImE+fj8xIn0=', ['title' => 'a>~?1']],
    'slash' => ['eyJ0aXRsZSI6ImE/In0=', ['title' => 'a?']],
    'double padding' => ['eyJpZCI6MTIzfQ==', ['id' => 123]],
]);

it('still throws for text that is not a cursor', function (string $cursor) {
    expect(fn () => Cursor::decode($cursor))->toThrow(PaginationException::class);
})->with([
    'hyphens' => ['not-a-cursor'],
    'underscores' => ['not_a_cursor'],
    'valid base64 but not JSON' => ['abcd'],
]);

it('encodes a cursor as its cursor string', function () {
    $cursor = new Cursor(['id' => 3]);

    expect(json_encode($cursor, JSON_THROW_ON_ERROR))->toBe('"eyJpZCI6M30"')
        ->and(JsonEncoder::encode($cursor))->toBe('"eyJpZCI6M30"');
});
