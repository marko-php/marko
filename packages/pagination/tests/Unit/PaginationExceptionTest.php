<?php

declare(strict_types=1);

use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Core\Exceptions\MarkoException;
use Marko\Pagination\Exceptions\PaginationException;

it('extends MarkoException', function () {
    $exception = new PaginationException('Test error');

    expect($exception)->toBeInstanceOf(MarkoException::class);
});

it('stores message correctly', function () {
    $exception = new PaginationException('Test pagination error');

    expect($exception->getMessage())->toBe('Test pagination error');
});

it('stores context correctly', function () {
    $exception = new PaginationException(message: 'Test error', context: 'test context');

    expect($exception->getContext())->toBe('test context');
});

it('stores suggestion correctly', function () {
    $exception = new PaginationException(message: 'Test error', context: 'context', suggestion: 'try this');

    expect($exception->getSuggestion())->toBe('try this');
});

it('has empty context by default', function () {
    $exception = new PaginationException('Test error');

    expect($exception->getContext())->toBe('');
});

it('has empty suggestion by default', function () {
    $exception = new PaginationException('Test error');

    expect($exception->getSuggestion())->toBe('');
});

it('creates invalidPage exception with helpful message', function () {
    $exception = PaginationException::invalidPage(0);

    expect($exception)->toBeInstanceOf(PaginationException::class)
        ->and($exception->getMessage())->toContain('0')
        ->and($exception->getContext())->not->toBeEmpty()
        ->and($exception->getSuggestion())->not->toBeEmpty();
});

it('creates invalidPerPage exception with helpful message', function () {
    $exception = PaginationException::invalidPerPage(0);

    expect($exception)->toBeInstanceOf(PaginationException::class)
        ->and($exception->getMessage())->toContain('0')
        ->and($exception->getContext())->not->toBeEmpty()
        ->and($exception->getSuggestion())->not->toBeEmpty();
});

it('creates invalidCursor exception with helpful message', function () {
    $exception = PaginationException::invalidCursor('bad-cursor');

    expect($exception)->toBeInstanceOf(PaginationException::class)
        ->and($exception->getMessage())->toContain('cursor')
        ->and($exception->getContext())->not->toBeEmpty()
        ->and($exception->getSuggestion())->not->toBeEmpty();
});

it('shows the client neither the cursor nor how it is decoded', function () {
    $exception = PaginationException::invalidCursor('bad-cursor');

    expect($exception->getResponseData())->toBe(['message' => 'Invalid cursor.'])
        ->and($exception->getHeaders())->toBeEmpty()
        ->and($exception->getContext())->toContain('bad-cursor');
});

it('gives page and config mistakes no HTTP status', function (PaginationException $exception) {
    expect($exception)->not->toBeInstanceOf(HttpExceptionInterface::class);
})->with([
    'invalid page' => fn () => PaginationException::invalidPage(0),
    'invalid per page' => fn () => PaginationException::invalidPerPage(0),
    'invalid max per page' => fn () => PaginationException::invalidMaxPerPage(0),
]);

it('creates invalidMaxPerPage exception naming pagination.max_per_page and the bad value', function () {
    $exception = PaginationException::invalidMaxPerPage(-5);

    expect($exception)->toBeInstanceOf(PaginationException::class)
        ->and($exception->getMessage())->toBe('pagination.max_per_page must be a positive integer, got -5')
        ->and($exception->getContext())->toBe('While reading pagination.max_per_page from the pagination config')
        ->and($exception->getSuggestion())->toBe('Set max_per_page to 1 or more in config/pagination.php');
});
